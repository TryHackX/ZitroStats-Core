"""Run with python tests/map_rotation_test.py (Pillow required)."""
import io
import json
import os
from pathlib import Path
import struct
import sys
import tempfile
import time
import unittest
from unittest.mock import patch
import zipfile

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
from map_assets import clean_pms, inspect_zip, pms
from map_rotation import GAME_WAIT, WEBCHAT_PENDING, Worker, rotation
from PIL import Image


def map_bytes():
    data=bytearray(88)
    struct.pack_into('<i',data,0,11)
    data[43:49]=b'\x05a.png'
    tri=bytearray(121)
    for i,(x,y) in enumerate([(0,0),(50,0),(0,100)]):
        struct.pack_into('<ff',tri,i*28,x,y)
    return bytes(data)+struct.pack('<i',1)+tri+struct.pack('<iiHiiiii',100,0,0,0,0,0,0,0)


def scenery_map(used, unused=(), texture=b'a.png'):
    """A map whose active props show the sceneries of used; unused only name entries no prop shows."""
    data=bytearray(map_bytes()[:88])
    data[43]=len(texture)
    data[44:44+len(texture)]=texture
    tri=bytearray(121)
    for i,(x,y) in enumerate([(0,0),(50,0),(0,100)]):
        struct.pack_into('<ff',tri,i*28,x,y)
    names=list(unused)+list(used)
    props=b''
    for i,name in enumerate(names,1):
        prop=bytearray(44)
        prop[0]=name in used
        struct.pack_into('<H',prop,2,i)
        struct.pack_into('<ii',prop,4,10,10)
        struct.pack_into('<5f',prop,12,1,2,0,1,1)
        props+=bytes(prop)
    table=b''.join(bytes([len(n)])+n+bytes(54-len(n)) for n in names)
    return (bytes(data)+struct.pack('<i',1)+bytes(tri)+struct.pack('<iiH',100,0,0)+struct.pack('<i',len(names))+props
            +struct.pack('<i',len(names))+table+struct.pack('<iii',0,0,0))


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

    def package(self,items,token='1',method=zipfile.ZIP_DEFLATED):
        path=self.state/'inbox'/(token*32+'.zip')
        with zipfile.ZipFile(path,'w',method) as z:
            for name,data in items: z.writestr(name,data)
        return path

    def review(self,path):
        return json.loads((self.state/'reviews'/(path.stem+'.json')).read_text(encoding='utf8'))

    def inspect(self,path):
        self.worker.apply(dict(action='inspect',id=path.stem))
        return self.review(path)

    def test_installed_download_and_repacked_pending(self):
        items=[('maps/base.pms',map_bytes()),('textures/a.png',self.png.getvalue()),('textures/edges/a.png',self.png.getvalue())]
        installed=self.package(items)
        self.assertEqual(self.inspect(installed)['reason'],'installed')
        self.assertEqual(self.review(installed)['status'],'duplicate')
        self.assertFalse(installed.exists())
        first=self.package([('maps/new.pms',map_bytes()),items[1]],'2')
        self.assertEqual(self.inspect(first)['status'],'pending')
        repeated=self.package([('maps/NEW.pms',map_bytes())],'3',zipfile.ZIP_STORED)
        self.assertEqual(self.inspect(repeated)['reason'],'pending')
        self.worker.apply(dict(action='reject',id='4'*32,ref=first.stem))
        after_rejection=self.package([('maps/new.pms',map_bytes())],'5')
        self.assertEqual(self.inspect(after_rejection)['status'],'pending')

    def test_late_install_and_legacy_comparison(self):
        path=self.package([('maps/base.pms',map_bytes())])
        checked=inspect_zip(path,self.worker.files)
        record=self.state/'reviews'/(path.stem+'.json')
        record.write_text(json.dumps(dict(id=path.stem,status='pending',**{k:checked[k] for k in ('maps','files','bytes','conflicts')})))
        self.worker.restore_reviews()
        self.assertEqual(self.review(path)['blocked_reason'],'installed')
        self.assertEqual(self.review(path)['status'],'pending')
        self.assertTrue(path.is_file())
        with self.assertRaisesRegex(ValueError,'installed'):
            self.worker.apply(dict(action='approve',id='2'*32,ref=path.stem))
        later=self.package([('maps/new.pms',map_bytes())],'3')
        self.inspect(later)
        (self.root/'maps/new.pms').write_bytes(map_bytes())
        with self.assertRaisesRegex(ValueError,'installed'):
            self.worker.apply(dict(action='approve',id='4'*32,ref=later.stem))
        self.assertEqual(self.review(later)['blocked_reason'],'installed')

    def test_removing_duplicates_preserves_shared_files_rotation_and_pending_owner(self):
        self.worker.catalog()
        installed=self.package([('maps/base.pms',map_bytes())])
        first=self.inspect(installed)
        public_thumb=self.state/'thumbs'/(first['maps'][0]['thumb']+'.png')
        gameside=self.root/'maps/base.pms'
        before=rotation(self.root)
        self.worker.apply(dict(action='deduplicate',id='a'*32,ref=installed.stem))
        self.assertTrue(public_thumb.is_file())
        self.assertEqual(gameside.read_bytes(),map_bytes())
        self.assertEqual(rotation(self.root),before)
        self.assertFalse((self.state/'reviews'/(installed.stem+'.json')).exists())
        self.worker.apply(dict(action='deduplicate',id='b'*32,ref=installed.stem))
        receipt=json.loads((self.state/'jobs'/(installed.stem+'.json')).read_text())
        self.assertEqual(receipt['outcome'],'duplicate_removed')

        items=[('maps/new.pms',map_bytes()+bytes(1))]
        owner=self.package(items,'2')
        pending=self.inspect(owner)
        copy=self.package(items,'3')
        self.assertEqual(self.inspect(copy)['reason'],'pending')
        self.worker.apply(dict(action='deduplicate',id='c'*32,ref=copy.stem))
        self.assertTrue((self.state/'thumbs'/(pending['maps'][0]['thumb']+'.png')).is_file())
        self.assertTrue(owner.is_file())
        self.assertEqual(self.review(owner),pending)
        self.assertEqual(self.inspect(self.package(items,'4'))['reason'],'pending')
        with self.assertRaisesRegex(ValueError,'Only duplicate'):
            self.worker.apply(dict(action='deduplicate',id='c'*32,ref=owner.stem))
        with self.assertRaisesRegex(ValueError,'Unknown submission'):
            self.worker.apply(dict(action='deduplicate',id='c'*32,ref='9'*32))

    def test_legacy_duplicate_removal_reclaims_orphan_preview_and_survives_retry(self):
        items=[('maps/off_rotation.pms',map_bytes()+bytes(1))]
        archive=self.package(items)
        review=self.inspect(archive)
        (self.root/'maps/off_rotation.pms').write_bytes(items[0][1])
        record=self.state/'reviews'/(archive.stem+'.json')
        thumb=self.state/'thumbs'/(review['maps'][0]['thumb']+'.png')
        review.pop('schema')
        record.write_text(json.dumps(review))
        self.worker.scan()
        self.worker.restore_reviews()
        review=self.review(archive)
        self.assertEqual(review['blocked_reason'],'installed')
        self.assertTrue(archive.is_file() and thumb.is_file())
        job=dict(action='deduplicate',id='d'*32,ref=archive.stem)
        record.write_text(json.dumps(dict(review,installing='e'*32)))
        with self.assertRaisesRegex(ValueError,'Only duplicate'):
            self.worker.apply(job)
        self.assertTrue(record.is_file() and archive.is_file())
        record.write_text(json.dumps(review))
        with patch('map_rotation.save',side_effect=OSError('Interrupted')):
            with self.assertRaises(OSError):
                self.worker.apply(job)
        self.assertTrue(record.is_file())
        self.worker.apply(job)
        self.assertFalse(record.exists() or archive.exists() or thumb.exists())
        self.assertEqual((self.root/'maps/off_rotation.pms').read_bytes(),items[0][1])

    def test_reviewed_map_update_keeps_previous_pms_and_rechecks_its_version(self):
        original=map_bytes()
        updated=original+bytes(2)
        path=self.package([('maps/base.pms',updated)])
        review=self.inspect(path)
        self.assertEqual(review['updates'],['maps/base.pms'])
        request=dict(action='approve',id='2'*32,ref=path.stem)
        with self.assertRaisesRegex(ValueError,'Confirm'):
            self.worker.apply(request)
        target=self.root/'maps/base.pms'
        self.assertEqual(target.read_bytes(),original)
        target.write_bytes(original+bytes(3))
        with self.assertRaisesRegex(ValueError,'changed since review'):
            self.worker.apply(dict(request,confirm_updates=True))
        target.write_bytes(original)
        self.worker.apply(dict(request,confirm_updates=True))
        self.assertEqual(target.read_bytes(),updated)
        previous=review['previous']['maps/base.pms']
        self.assertEqual((self.state/'cache/map-backups'/(previous+'.pms')).read_bytes(),original)

    def test_missing_and_conflicting_assets_do_not_enter_the_queue(self):
        incomplete=self.package([('maps/new.pms',map_bytes()),('missing-assets.txt',b'textures/b.png')],'3')
        with self.assertRaisesRegex(ValueError,'missing-assets report'):
            self.inspect(incomplete)
        self.assertEqual(self.review(incomplete)['reason'],'export_warning')
        path=self.package([('maps/new.pms',map_bytes().replace(b'a.png',b'b.png'))])
        self.assertEqual(self.inspect(path)['reason'],'missing')
        changed=io.BytesIO()
        Image.new('RGB',(3,3),'green').save(changed,format='PNG')
        path=self.package([('maps/new.pms',map_bytes()),('textures/a.png',changed.getvalue())],'2')
        self.assertEqual(self.inspect(path)['reason'],'conflict')
        self.assertEqual(self.review(path)['status'],'invalid')
        self.assertFalse(path.exists())

    def test_interrupted_publish_can_finish_without_clobbering_assets(self):
        manifest=[('maps/new.pms',map_bytes().replace(b'a.png',b'b.png')),('textures/b.png',self.png.getvalue())]
        archive=self.package(manifest)
        self.inspect(archive)
        publish='rename' if os.name=='nt' else 'link'
        original=getattr(os,publish)

        def partial_publish(src,dst):
            if Path(dst).parent==self.root/'maps':
                raise OSError('Interrupted publish')
            original(src,dst)

        job=dict(action='approve',id='2'*32,ref=archive.stem)
        with patch.object(os,publish,partial_publish), self.assertRaisesRegex(OSError,'Interrupted publish'):
            self.worker.apply(job)
        self.assertTrue((self.root/'textures/b.png').is_file())
        self.assertFalse((self.root/'maps/new.pms').is_file())
        with self.assertRaisesRegex(ValueError,'retry'):
            self.worker.apply(dict(action='reject',id='3'*32,ref=archive.stem))
        self.worker.apply(dict(job,id='4'*32))
        self.assertEqual(self.review(archive)['status'],'approved')
        self.assertEqual((self.root/'maps/new.pms').read_bytes(),manifest[0][1])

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

    def test_delayed_removal_waits_and_can_be_cancelled(self):
        inbox=self.state/'inbox'
        (self.root/'maps/other.pms').write_bytes(map_bytes())
        (self.root/'mapslist.txt').write_text('base\nother\n')
        self.worker.scan()
        _,rev,_=rotation(self.root)
        def queue(token,name,wait):
            (inbox/(token*32+'.json')).write_text(json.dumps(dict(id=token*32,action='remove',name=name,revision=rev,not_before=wait)))
        queue('5','other',2**40)
        self.assertFalse(self.worker.jobs())
        self.assertTrue((inbox/('5'*32+'.json')).is_file())
        # the website cancels by renaming: the worker never sees the job again
        (inbox/('5'*32+'.json')).rename(inbox/('5'*32+'.cancel'))
        queue('6','other',1)
        self.assertTrue(self.worker.jobs())
        self.assertEqual(rotation(self.root)[0],['base'])
        self.assertEqual(json.loads((self.state/'jobs'/('6'*32+'.json')).read_text())['status'],'ok')
        self.assertFalse((self.state/'jobs'/('5'*32+'.json')).exists())
        self.assertFalse((inbox/('6'*32+'.json')).exists() or (inbox/('6'*32+'.work')).exists())

    def test_single_edits_wait_for_the_game_and_apply_to_the_list_as_it_is(self):
        inbox=self.state/'inbox'
        for name in ('one','two','three'): (self.root/'maps'/(name+'.pms')).write_bytes(map_bytes())
        self.worker.scan()
        _,rev,_=rotation(self.root)
        now=time.time()
        def queue(token,age,**job):
            path=inbox/(token*32+'.json')
            path.write_text(json.dumps(dict(id=token*32,revision=rev,**job)))
            os.utime(path,(now-age,now-age))
        def result(token):
            path=self.state/'jobs'/(token*32+'.json')
            return json.loads(path.read_text()) if path.exists() else None
        # two adds made for the same list: the second waits in the inbox while the game loads the first
        queue('a',20,action='add',name='one')
        queue('b',10,action='add',name='two')
        self.assertTrue(self.worker.jobs())
        self.assertEqual(rotation(self.root)[0],['base','one'])
        self.assertIsNone(result('b'))
        self.assertTrue((inbox/('b'*32+'.json')).is_file())
        self.assertFalse(self.worker.jobs())
        # a whole list does not wait: it was made for the list it would replace
        queue('c',5,action='replace',names=['base'])
        self.worker.jobs()
        self.assertIn('acknowledge',result('c')['message'])
        (self.worker.script/'rotation.ack').write_text('a'*32)
        self.worker.sync()
        self.assertTrue(self.worker.jobs())
        self.assertEqual(rotation(self.root)[0],['base','one','two'])
        self.assertEqual(result('b')['status'],'ok')
        self.assertFalse((inbox/('b'*32+'.json')).exists() or (inbox/('b'*32+'.work')).exists())
        # a due removal waits the same way; an add that waited too long gives up
        queue('d',GAME_WAIT+60,action='add',name='three')
        queue('e',1,action='remove',name='one',not_before=1)
        self.worker.jobs()
        self.assertIn('acknowledge',result('d')['message'])
        self.assertTrue((inbox/('e'*32+'.json')).is_file())
        (self.worker.script/'rotation.ack').write_text('b'*32)
        self.worker.sync()
        self.assertTrue(self.worker.jobs())
        self.assertEqual(rotation(self.root)[0],['base','two'])
        self.assertEqual(result('e')['status'],'ok')

    def test_claimed_job_survives_a_crash(self):
        _,rev,_=rotation(self.root)
        work=self.state/'inbox'/('7'*32+'.work')
        work.write_text(json.dumps(dict(id='7'*32,action='remove',name='nothing',revision=rev)))
        self.worker.jobs()
        self.assertFalse(work.exists())
        self.assertTrue((self.state/'jobs'/('7'*32+'.json')).is_file())

    def test_web_chat_lines_reach_the_game_folder_and_leave_no_result(self):
        """7.3.0: a line of the website's chat becomes webchat-<ms>-<id>.txt beside the library (name, text, UTF-8);
        a stale, a malformed or one more than WEBCHAT_PENDING waiting line is dropped; none leaves a job result."""
        script=self.root/'scripts/ZitroStats-Core'
        def queue(token,**job):
            job=dict(id=token*32,action='say',**job)
            (self.state/'inbox'/(token*32+'.json')).write_text(json.dumps(job),encoding='utf8')
        now=int(time.time())
        queue('a',name='Ola\u017c',text='cze\u015b\u0107 "wszystkim"',at=now)
        queue('b',name='Old',text='too late',at=now-3600)
        queue('c',name='Bad',text='line\nbreak',at=now)
        queue('d',name='',text='nobody',at=now)
        self.worker.jobs()
        files=sorted(script.glob('webchat-*.txt'))
        self.assertEqual(len(files),1)
        self.assertRegex(files[0].name,r'^webchat-\d{13}-aaaaaaaa\.txt$')
        self.assertEqual(files[0].read_bytes().decode('utf-8'),'Ola\u017c\ncze\u015b\u0107 "wszystkim"\n')
        self.assertEqual(list((self.state/'jobs').iterdir()),[])
        self.assertEqual(list((self.state/'inbox').iterdir()),[])
        for n in range(WEBCHAT_PENDING):
            (script/('webchat-%013d-x.txt'%n)).write_text('a\nb\n')
        queue('e',name='Ann',text='one too many',at=now)
        self.worker.jobs()
        self.assertFalse(any('Ann' in f.read_text(encoding='utf-8') for f in script.glob('webchat-*.txt')))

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
            [('maps/test.pms',map_bytes()),('textures/a.png',b'not an image')]]
        for items in cases:
            with self.subTest(items=items[0][0]), self.assertRaises((ValueError,OSError)):
                inspect_zip(self.package(items),self.worker.files)
        # 7.4.0: a file no map uses is listed and left out, not a reason to refuse the package
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('scenery-gfx/unused.png',self.png.getvalue())]),self.worker.files)
        self.assertEqual(checked['unused'],['scenery-gfx/unused.png'])
        self.assertEqual(checked['changes'],['maps/test.pms'])
        other=io.BytesIO()
        Image.new('RGB',(3,3),'green').save(other,format='PNG')
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('textures/a.png',other.getvalue())]),self.worker.files)
        self.assertEqual(checked['conflicts'],['textures/a.png'])


    def test_a_map_goes_in_without_unused_scenery_and_unused_files_stay_out(self):
        original=scenery_map([b'tree.png'],[b'old.png',b'gone.png'])
        cleaned,total,removed=clean_pms(original)
        self.assertEqual((total,removed),(3,['old.png','gone.png']))
        self.assertEqual(len(original)-len(cleaned),110)
        self.assertEqual(pms(cleaned,True)[1],pms(original,True)[1])
        archive=self.package([('maps/clean.pms',original),('scenery-gfx/tree.png',self.png.getvalue()),
                              ('scenery-gfx/old.png',self.png.getvalue())])
        review=self.inspect(archive)
        self.assertEqual(review['status'],'pending')
        self.assertEqual(review['unused'],['scenery-gfx/old.png'])
        self.assertEqual(review['maps'][0]['scenery_removed'],['old.png','gone.png'])
        self.assertEqual(review['maps'][0]['files'],['maps/clean.pms','scenery-gfx/tree.png'])
        self.worker.apply(dict(action='approve',id='2'*32,ref=archive.stem,maps={'clean':'files'}))
        self.assertEqual((self.root/'maps/clean.pms').read_bytes(),cleaned)
        self.assertTrue((self.root/'scenery-gfx/tree.png').is_file())
        self.assertFalse((self.root/'scenery-gfx/old.png').exists())
        self.assertEqual(rotation(self.root)[0],['base'])
        self.assertEqual(self.review(archive)['decisions'],{'clean':'files'})
        # the same package again: its map is installed (cleaned or not, it is the same map)
        again=self.package([('maps/clean.pms',original),('scenery-gfx/tree.png',self.png.getvalue())],'5')
        self.assertEqual(self.inspect(again)['reason'],'installed')

    def test_each_map_of_a_package_has_its_own_decision(self):
        broken=map_bytes().replace(b'a.png',b'b.png')
        archive=self.package([('maps/one.pms',map_bytes()),('maps/two.pms',map_bytes()),('maps/three.pms',broken)])
        review=self.inspect(archive)
        # the map with a missing texture stays out, the others can go in
        self.assertEqual(review['status'],'pending')
        self.assertNotIn('blocked_reason',review)
        self.assertEqual({m['name']:bool(m['missing']) for m in review['maps']},{'one':False,'two':False,'three':True})
        _,rev,_=rotation(self.root)
        with self.assertRaisesRegex(ValueError,'Unresolved'):
            self.worker.apply(dict(action='approve',id='2'*32,ref=archive.stem,revision=rev,maps={'one':'rotation','three':'files'}))
        with self.assertRaisesRegex(ValueError,'at least one'):
            self.worker.apply(dict(action='approve',id='3'*32,ref=archive.stem,revision=rev,maps={'one':'skip'}))
        self.worker.apply(dict(action='approve',id='4'*32,ref=archive.stem,revision=rev,maps={'one':'rotation','two':'skip','three':'skip'}))
        self.assertTrue((self.root/'maps/one.pms').is_file())
        self.assertFalse((self.root/'maps/two.pms').exists())
        self.assertEqual(rotation(self.root)[0],['base','one'])
        self.assertEqual(self.review(archive)['decisions'],{'one':'rotation','two':'skip','three':'skip'})

    def test_a_package_approved_elsewhere_installs_here_without_the_rotation(self):
        other_root,other_state=self.root.parent/'game2',self.root.parent/'exchange2'
        for folder in ('maps','textures','textures/edges','scenery-gfx','scripts/ZitroStats-Core'):
            (other_root/folder).mkdir(parents=True,exist_ok=True)
        (other_root/'textures/a.png').write_bytes(self.png.getvalue())
        (other_root/'mapslist.txt').write_text('base\n')
        other=Worker(other_root,other_state)
        other.scan()
        items=[('maps/one.pms',scenery_map([b'tree.png'],[b'old.png'])),('maps/two.pms',map_bytes().replace(b'a.png',b'c.png')),
               ('scenery-gfx/tree.png',self.png.getvalue())]
        ref='6'*32
        with zipfile.ZipFile(other_state/'inbox'/(ref+'.zip'),'w') as z:
            for name,data in items: z.writestr(name,data)
        note=other.apply(dict(action='install',id=ref,ref=ref,maps={'one':'rotation','two':'files'},origin=1))
        self.assertEqual((note['installed'],note['left'],note['kept']),(['one'],['two'],[]))
        self.assertIn('left out',note['message'])
        self.assertEqual(json.loads((other_state/'reviews'/(ref+'.json')).read_text())['origin'],1)
        self.assertEqual((other_root/'maps/one.pms').read_bytes(),clean_pms(items[0][1])[0])
        self.assertFalse((other_root/'maps/two.pms').exists())
        self.assertEqual(rotation(other_root)[0],['base'])
        # a retry says the same and changes nothing
        self.assertEqual(other.apply(dict(action='install',id=ref,ref=ref,maps={'one':'files'}))['installed'],['one'])


    def test_a_review_of_7_3_gets_the_maps_of_7_4_and_keeps_its_pictures(self):
        archive=self.package([('maps/one.pms',map_bytes()),('maps/two.pms',map_bytes().replace(b'a.png',b'b.png'))])
        review=self.inspect(archive)
        thumbs={m['name']:m['thumb'] for m in review['maps']}
        # as the worker of 7.3.0 left it: one problem for the whole package, nothing for each map
        for m in review['maps']:
            for key in ('files','conflicts','update','scenery','scenery_removed'): m.pop(key)
        review.pop('unused')
        review.update(schema=2,blocked_reason='missing',error='Required map assets are missing.')
        (self.state/'reviews'/(archive.stem+'.json')).write_text(json.dumps(review),encoding='utf8')
        self.worker.restore_reviews()
        upgraded=self.review(archive)
        self.assertEqual(upgraded['schema'],3)
        self.assertNotIn('blocked_reason',upgraded)
        self.assertEqual({m['name']:m['thumb'] for m in upgraded['maps']},thumbs)
        self.assertEqual([m['files'] for m in upgraded['maps']],[['maps/one.pms'],['maps/two.pms']])


if __name__=='__main__':
    unittest.main()
