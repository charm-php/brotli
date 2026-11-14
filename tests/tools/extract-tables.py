"""Extracts the RFC 7932 static tables from the system libbrotli: the dictionary (resources/dictionary.bin),
the 121 transforms and the literal context lookup table (printed as JSON for src generation)."""
import ctypes, hashlib, json, os, sys
sys.path.insert(0, os.path.dirname(__file__))
import libbrotli as b

root = os.path.join(os.path.dirname(__file__), '..', '..')
d = b.dictionary()
assert len(d) == 122784 and hashlib.sha256(d).hexdigest() == '20e42eb1b511c21806d4d227d07e5dd06877d8ce7b3a817f378f313653f35c70'
open(os.path.join(root, 'resources', 'dictionary.bin'), 'wb').write(d)
dd = b.common.BrotliGetDictionary().contents
size_bits = list(dd.size_bits_by_length)
offsets = list(dd.offsets_by_length)

class T(ctypes.Structure):
    _fields_ = [('prefix_suffix_size', ctypes.c_uint16), ('prefix_suffix', ctypes.POINTER(ctypes.c_uint8)),
                ('prefix_suffix_map', ctypes.POINTER(ctypes.c_uint16)), ('num_transforms', ctypes.c_uint32),
                ('transforms', ctypes.POINTER(ctypes.c_uint8)), ('params', ctypes.POINTER(ctypes.c_uint8)),
                ('cutOffTransforms', ctypes.c_int16 * 10)]
b.common.BrotliGetTransforms.restype = ctypes.POINTER(T)
t = b.common.BrotliGetTransforms().contents
ps = ctypes.string_at(t.prefix_suffix, t.prefix_suffix_size)
def s(i):
    off = t.prefix_suffix_map[i]
    return ps[off + 1: off + 1 + ps[off]].decode('latin1')
transforms = [[s(t.transforms[3*i]), t.transforms[3*i+1], s(t.transforms[3*i+2])] for i in range(t.num_transforms)]
assert len(transforms) == 121 and all(x[1] <= 20 for x in transforms)
lut = list(ctypes.string_at(ctypes.addressof(ctypes.c_uint8.in_dll(b.common, '_kBrotliContextLookupTable')), 2048))
json.dump({'sizeBitsByLength': size_bits, 'offsetsByLength': offsets, 'transforms': transforms, 'contextLookup': lut},
          open(os.path.join(root, 'tests', 'tools', 'tables.json'), 'w'))
print('ok', size_bits[:26], transforms[:6])
