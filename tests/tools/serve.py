"""A request/response server around libbrotli for the PHP tests and fuzzers (run with `python3 -I`).

Each request on stdin: 1 byte op, 4 bytes little-endian length, payload.
  op 'd': payload = a Brotli stream.   Reply: 1 byte (1 = accepted, 0 = rejected), 4 bytes length, decoded bytes.
  op 'c': payload = JSON line (keyword arguments of libbrotli.compress), then the data after the first newline.
          Reply: 1, 4 bytes length, compressed bytes.
Closing stdin ends the server.
"""
import json, os, struct, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import libbrotli as b


def main():
    inp, out = sys.stdin.buffer, sys.stdout.buffer
    while True:
        h = inp.read(5)
        if len(h) < 5:
            return
        op, n = h[:1], struct.unpack('<I', h[1:])[0]
        payload = inp.read(n)
        if op == b'd':
            r = b.decompress(payload)
            ok, data = (0, b'') if r is None else (1, r)
        elif op == b'c':
            nl = payload.index(b'\n')
            params = json.loads(payload[:nl])
            ok, data = 1, b.compress(payload[nl + 1:], **params)
        else:
            return
        out.write(bytes([ok]) + struct.pack('<I', len(data)) + data)
        out.flush()


main()
