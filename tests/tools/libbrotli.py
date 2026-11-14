"""ctypes binding to the system libbrotli (the reference implementation), used as the test oracle."""
import ctypes, ctypes.util

enc = ctypes.CDLL(ctypes.util.find_library('brotlienc') or 'libbrotlienc.so.1')
dec = ctypes.CDLL(ctypes.util.find_library('brotlidec') or 'libbrotlidec.so.1')
common = ctypes.CDLL(ctypes.util.find_library('brotlicommon') or 'libbrotlicommon.so.1')

# BrotliEncoderParameter ids
QUALITY, LGWIN, MODE, LGBLOCK, DISABLE_LITERAL_CONTEXT_MODELING, SIZE_HINT, LARGE_WINDOW, NPOSTFIX, NDIRECT = 1, 2, 0, 3, 4, 5, 6, 7, 8

enc.BrotliEncoderCreateInstance.restype = ctypes.c_void_p
enc.BrotliEncoderCreateInstance.argtypes = [ctypes.c_void_p] * 3
enc.BrotliEncoderSetParameter.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_uint32]
enc.BrotliEncoderDestroyInstance.argtypes = [ctypes.c_void_p]
enc.BrotliEncoderCompressStream.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.POINTER(ctypes.c_size_t), ctypes.POINTER(ctypes.c_void_p),
                                            ctypes.POINTER(ctypes.c_size_t), ctypes.POINTER(ctypes.c_void_p), ctypes.c_void_p]
enc.BrotliEncoderIsFinished.argtypes = [ctypes.c_void_p]
OP_PROCESS, OP_FLUSH, OP_FINISH = 0, 1, 2


def compress(data: bytes, quality=11, lgwin=22, mode=0, large_window=False, lgblock=0, npostfix=None, ndirect=None,
             disable_literal_context_modeling=False, flush_every=0) -> bytes:
    s = enc.BrotliEncoderCreateInstance(None, None, None)
    for k, v in ((QUALITY, quality), (LGWIN, lgwin), (MODE, mode), (LARGE_WINDOW, int(large_window)),
                 (LGBLOCK, lgblock), (DISABLE_LITERAL_CONTEXT_MODELING, int(disable_literal_context_modeling))):
        assert enc.BrotliEncoderSetParameter(s, k, v)
    if npostfix is not None:
        assert enc.BrotliEncoderSetParameter(s, NPOSTFIX, npostfix)
    if ndirect is not None:
        assert enc.BrotliEncoderSetParameter(s, NDIRECT, ndirect)
    out = bytearray()
    buf = ctypes.create_string_buffer(1 << 16)
    pieces = [data[i:i + flush_every] for i in range(0, len(data), flush_every)] if flush_every else [data]
    for idx, piece in enumerate(pieces + [b'']):
        last = idx == len(pieces)
        src = ctypes.create_string_buffer(piece, len(piece)) if piece else None
        avail_in = ctypes.c_size_t(len(piece))
        next_in = ctypes.c_void_p(ctypes.addressof(src) if src else None)
        op = OP_FINISH if last else (OP_FLUSH if flush_every else OP_PROCESS)
        while True:
            avail_out = ctypes.c_size_t(len(buf))
            next_out = ctypes.c_void_p(ctypes.addressof(buf))
            assert enc.BrotliEncoderCompressStream(s, op, ctypes.byref(avail_in), ctypes.byref(next_in),
                                                   ctypes.byref(avail_out), ctypes.byref(next_out), None)
            out += buf.raw[:len(buf) - avail_out.value]
            if last:
                if enc.BrotliEncoderIsFinished(s):
                    break
            elif avail_in.value == 0 and avail_out.value != 0:
                break
    enc.BrotliEncoderDestroyInstance(s)
    return bytes(out)


dec.BrotliDecoderDecompress.argtypes = [ctypes.c_size_t, ctypes.c_char_p, ctypes.POINTER(ctypes.c_size_t), ctypes.c_char_p]
dec.BrotliDecoderCreateInstance.restype = ctypes.c_void_p
dec.BrotliDecoderCreateInstance.argtypes = [ctypes.c_void_p] * 3
dec.BrotliDecoderSetParameter.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_uint32]
dec.BrotliDecoderDestroyInstance.argtypes = [ctypes.c_void_p]
dec.BrotliDecoderDecompressStream.argtypes = [ctypes.c_void_p, ctypes.POINTER(ctypes.c_size_t), ctypes.POINTER(ctypes.c_void_p),
                                              ctypes.POINTER(ctypes.c_size_t), ctypes.POINTER(ctypes.c_void_p), ctypes.c_void_p]


def decompress(data: bytes, large_window=True) -> bytes | None:
    """Returns None when the reference decoder rejects the stream."""
    s = dec.BrotliDecoderCreateInstance(None, None, None)
    dec.BrotliDecoderSetParameter(s, 1, int(large_window))  # BROTLI_DECODER_PARAM_LARGE_WINDOW
    src = ctypes.create_string_buffer(data, len(data))
    avail_in = ctypes.c_size_t(len(data))
    next_in = ctypes.c_void_p(ctypes.addressof(src))
    out = bytearray()
    buf = ctypes.create_string_buffer(1 << 16)
    try:
        while True:
            avail_out = ctypes.c_size_t(len(buf))
            next_out = ctypes.c_void_p(ctypes.addressof(buf))
            r = dec.BrotliDecoderDecompressStream(s, ctypes.byref(avail_in), ctypes.byref(next_in),
                                                  ctypes.byref(avail_out), ctypes.byref(next_out), None)
            out += buf.raw[:len(buf) - avail_out.value]
            if r == 1:  # SUCCESS
                return bytes(out) if avail_in.value == 0 else None
            if r == 3:  # NEEDS_MORE_OUTPUT
                continue
            return None  # ERROR or NEEDS_MORE_INPUT (truncated)
    finally:
        dec.BrotliDecoderDestroyInstance(s)


class _Dict(ctypes.Structure):
    _fields_ = [('size_bits_by_length', ctypes.c_uint8 * 32), ('offsets_by_length', ctypes.c_uint32 * 32),
                ('data_size', ctypes.c_size_t), ('data', ctypes.POINTER(ctypes.c_uint8))]


common.BrotliGetDictionary.restype = ctypes.POINTER(_Dict)


def dictionary() -> bytes:
    d = common.BrotliGetDictionary().contents
    return ctypes.string_at(d.data, d.data_size)


def version() -> str:
    v = dec.BrotliDecoderVersion()
    return f'{v >> 24}.{(v >> 12) & 0xfff}.{v & 0xfff}'
