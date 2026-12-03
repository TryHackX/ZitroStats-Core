"""Run with python tests/map_rotation_test.py (Pillow required)."""
import io
import json
from pathlib import Path
import struct
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
from map_assets import inspect_zip, pms
from map_rotation import Worker, rotation
from PIL import Image


def map_bytes():
    data=bytearray(88)
    struct.pack_into('<i',data,0,11)
    data[43:49]=b'\x05a.png'
    tri=bytearray(121)
    for i,(x,y) in enumerate([(0,0),(50,0),(0,100)]):
        struct.pack_into('<ff',tri,i*28,x,y)
    return bytes(data)+struct.pack('<i',1)+tri+struct.pack('<iiHiiiii',100,0,0,0,0,0,0,0)


class RotationTests(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        base=Path(tmp.name)
        self.root=base/'game'
        self.state=base/'exchange'
        for folder in ('maps','textures','textures/edges','scenery-gfx','scripts/ZitroStats-Core'):
            (self.root/folder).mkdir(parents=True,exist_ok=True)
        self.worker=Worker(self.root,self.state)
        self.png=io.BytesIO()
        Image.new('RGB',(2,2),'blue').save(self.png,format='PNG')
        for folder in ('textures','textures/edges'):
            (self.root/folder/'a.png').write_bytes(self.png.getvalue())
        (self.root/'maps/base.pms').write_bytes(map_bytes())
        (self.root/'mapslist.txt').write_text('base\n')
        self.worker.scan()

    def package(self,items):
        path=self.state/'inbox'/('1'*32+'.zip')
        with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
            for name,data in items: z.writestr(name,data)
        return path

    def test_submit_approve_reload_and_conflict(self):
        self.worker.catalog()
        with zipfile.ZipFile(self.state/'rotation.zip') as z:
            self.assertEqual(set(z.namelist()),{'maps/base.pms','textures/a.png','textures/edges/a.png','mapslist_rotation.txt'})
        path=self.package([('maps/new.pms',map_bytes())])
        self.worker.apply(dict(action='inspect',id=path.stem))
        self.assertFalse((self.root/'maps/new.pms').exists())
        review=json.loads((self.state/'reviews'/(path.stem+'.json')).read_text())
        self.assertEqual(review['maps'][0]['height'],100)
        self.assertTrue((self.state/'thumbs'/(review['maps'][0]['thumb']+'.png')).is_file())
        _,rev,_=rotation(self.root)
        request=dict(action='approve',id='2'*32,ref=path.stem,append=True,revision=rev)
        self.worker.apply(request)
        self.worker.apply(request)
        self.assertEqual(rotation(self.root)[0],['base','new'])
        self.assertEqual((self.worker.script/'rotation.request').read_text(),request['id'])
        (self.worker.script/'rotation.ack').write_text(request['id'])
        self.worker.sync()
        self.assertEqual(json.loads((self.state/'reload.json').read_text())['status'],'loaded')
        with self.assertRaisesRegex(ValueError,'changed'): self.worker.apply(dict(action='remove',id='3'*32,name='new',revision=rev))
        self.worker.apply(dict(action='remove',id='4'*32,name='new',revision=rotation(self.root)[1]))
        self.assertTrue((self.root/'maps/new.pms').is_file())

    def test_validation(self):
        bmp=io.BytesIO()
        Image.new('RGB',(16,16)).save(bmp,format='BMP')
        # A readable BMP header can still be followed by incomplete pixel data.
        with self.assertRaises((ValueError,OSError)):
            inspect_zip(self.package([('maps/new.pms',map_bytes().replace(b'a.png',b'a.bmp')),
                                      ('textures/a.bmp',bmp.getvalue()[:-100])]),self.worker.files)
        self.assertEqual(pms(map_bytes()+bytes(8),True)[0]['width'],50)
        cases=[
            [('maps/test.pms',b'Incomplete')],
            [('maps/test.pms',map_bytes()),('src/readme.txt',b'x')],
            [('maps/test.pms',map_bytes()),('maps/Test.pms',map_bytes())],
            [('maps/test.pms',map_bytes()),('textures/a.png',b'not an image')],
            [('maps/test.pms',map_bytes()),('scenery-gfx/unused.png',self.png.getvalue())]]
        for items in cases:
            with self.subTest(items=items[0][0]), self.assertRaises((ValueError,OSError)):
                inspect_zip(self.package(items),self.worker.files)
        other=io.BytesIO()
        Image.new('RGB',(3,3),'green').save(other,format='PNG')
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('textures/a.png',other.getvalue())]),self.worker.files)
        self.assertEqual(checked['conflicts'],['textures/a.png'])


if __name__=='__main__':
    unittest.main()
