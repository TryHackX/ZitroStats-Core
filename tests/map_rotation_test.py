"""Run with python tests/map_rotation_test.py (Pillow required)."""
import errno
import io
import json
import os
from pathlib import Path
import shutil
import struct
import sys
import tempfile
import time
import tracemalloc
from types import SimpleNamespace
import unittest
from unittest.mock import patch
import zipfile
import zlib

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
from map_assets import clean_pms, component, image_names, inspect_zip, pms
from map_rotation import BUILD_WAIT, GAME_WAIT, REMOVED_DAYS, VERIFY_WAIT, WEBCHAT_LINE, WEBCHAT_PENDING, Commands, Worker, rotation
from map_share import PREFIX, Later, write_identity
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


class Killed(BaseException):
    """The worker ends in the middle of a job: no handler of the worker sees it."""


class RotationTests(unittest.TestCase):
    def setUp(self):
        # the worker's own loop runs with a clock of the test: the thread of the commands (CommandsTests) stays out of it
        lane=patch('map_rotation.Commands')
        self.lane=lane.start()
        self.addCleanup(lane.stop)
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

    def queue(self,number,**job):
        ref='%032x'%number
        (self.state/'inbox'/(ref+'.json')).write_text(json.dumps(dict(id=ref,**job)),encoding='utf8')

    def answer(self,number):
        path=self.state/'jobs'/('%032x.json'%number)
        return json.loads(path.read_text(encoding='utf8')) if path.exists() else None

    def loaded(self):
        """The game loads the list it is asked to load."""
        asked=self.worker.script/'rotation.request'
        if asked.exists(): (self.worker.script/'rotation.ack').write_text(asked.read_text())

    def loop(self,passes,between=lambda n: None,options=()):
        """The worker's own loop with a clock of its own, 2 seconds a pass; between(n) comes after pass n. Returns the
        lines of its log and the numbers of passes done before each catalog."""
        import map_rotation
        done,built=[0],[]
        catalog=Worker.catalog
        def sleep(seconds):
            done[0]+=1
            between(done[0])
            if done[0]==passes: raise Killed()
        def counted(worker):
            catalog(worker)
            built.append(done[0])
        argv=['map_rotation.py','--game',str(self.root),'--exchange',str(self.state),*options]
        with patch.object(sys,'argv',argv), patch('map_rotation.time.sleep',sleep), patch.object(Worker,'catalog',counted), \
             patch('map_rotation.time.monotonic',lambda: 1000+2*done[0]), patch('sys.stderr',new_callable=io.StringIO) as log, \
             self.assertRaises(Killed):
            map_rotation.main()
        return log.getvalue().splitlines(),built

    def test_a_map_that_comes_in_the_same_moment_is_seen(self):
        """7.30.0: two changes of a folder in one tick of the file system's clock have one stamp."""
        self.worker.scan()
        same=self.worker.stamps()
        (self.root/'maps/late.pms').write_bytes(map_bytes())
        with patch.object(Worker,'stamps',lambda worker: same):
            self.assertNotEqual(self.worker.folder_stamps,self.worker.stamps())
            self.worker.scan()
            self.assertIn('maps/late.pms',self.worker.files)
            # a folder that has been quiet for a while is not read again
            with patch('map_rotation.time.time_ns',lambda: time.time()*10**9+10**9): self.worker.scan()
            self.assertEqual(self.worker.folder_stamps,self.worker.stamps())

    def test_the_commands_of_the_website_have_a_lane_of_their_own(self):
        """7.30.0: somebody waits for the answer to a command, so it does not stand behind the jobs of the loop; a pass
        by hand (--once) answers none."""
        import map_rotation
        with patch.object(sys,'argv',['map_rotation.py','--game',str(self.root),'--exchange',str(self.state),'--once']): map_rotation.main()
        self.lane.assert_not_called()
        self.loop(1)
        (call,)=self.lane.call_args_list
        self.assertEqual([Path(p).resolve() for p in call.args],[self.root.resolve(),self.state.resolve()])
        self.lane.return_value.start.assert_called_once_with()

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

    def test_conflicting_assets_do_not_enter_the_queue_and_missing_ones_wait_for_a_look(self):
        incomplete=self.package([('maps/new.pms',map_bytes()),('missing-assets.txt',b'textures/b.png')],'3')
        with self.assertRaisesRegex(ValueError,'missing-assets report'):
            self.inspect(incomplete)
        self.assertEqual(self.review(incomplete)['reason'],'export_warning')
        # 7.17.2: a map with a missing asset waits for a moderator, who can install it without the file after a look
        path=self.package([('maps/new.pms',map_bytes().replace(b'a.png',b'b.png'))])
        review=self.inspect(path)
        self.assertEqual((review['status'],review.get('reason'),review['maps'][0]['missing']),('pending',None,['textures/b.png']))
        self.assertTrue(path.exists())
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
        self.worker.apply(dict(job,id='4'*32))
        self.assertEqual(self.review(archive)['status'],'approved')
        self.assertEqual((self.root/'maps/new.pms').read_bytes(),manifest[0][1])

    def test_an_interrupted_installation_can_be_given_up(self):
        archive=self.package([('maps/new.pms',map_bytes().replace(b'a.png',b'b.png')),('textures/b.png',self.png.getvalue())])
        self.inspect(archive)
        publish='rename' if os.name=='nt' else 'link'
        original=getattr(os,publish)
        def partial_publish(src,dst):
            if Path(dst).parent==self.root/'maps': raise OSError('Interrupted publish')
            original(src,dst)
        approve=dict(action='approve',ref=archive.stem,maps={'new':'rotation'},append=True)
        with patch.object(os,publish,partial_publish), self.assertRaisesRegex(OSError,'Interrupted publish'):
            self.worker.apply(dict(approve,id='2'*32))
        # meanwhile another map of that name came to the server: the installation cannot be resumed
        (self.root/'maps/new.pms').write_bytes(map_bytes())
        with self.assertRaisesRegex(ValueError,'Installed files changed'):
            self.worker.apply(dict(approve,id='3'*32,confirm_updates=True))
        # while the game loads the list of this very package it stays
        reload=self.state/'reload.json'
        reload.write_text(json.dumps(dict(id='2'*32,status='pending')))
        with self.assertRaisesRegex(ValueError,'The game is loading'):
            self.worker.apply(dict(action='reject',id='4'*32,ref=archive.stem))
        self.assertEqual(self.review(archive)['installing'],'2'*32)
        reload.unlink()
        self.worker.apply(dict(action='reject',id='5'*32,ref=archive.stem))
        review=self.review(archive)
        self.assertEqual((review['status'],review['left'],'installing' in review),('rejected',['textures/b.png'],False))
        self.assertFalse(archive.exists())
        self.assertTrue((self.root/'textures/b.png').is_file())

    def test_a_row_of_edits_packs_the_archive_a_few_times(self):
        (self.root/'maps/other.pms').write_bytes(map_bytes())
        def between(n):
            self.loaded()
            if n<=80: self.queue(n,action='add' if n%2 else 'remove',name='other',revision='',not_before=1)
        log,built=self.loop(90,between)
        self.assertEqual((log,[self.answer(n)['status'] for n in range(1,81)]),([],['ok']*80))
        # the first one, one after two minutes of edits, one after the last of them
        self.assertEqual(len(built),3)
        self.assertGreater(built[1],BUILD_WAIT/2)
        catalog=json.loads((self.state/'catalog.json').read_text(encoding='utf8'))
        self.assertEqual(catalog['revision'],rotation(self.root)[1])

    def test_a_rotation_without_an_archive(self):
        def catalog(): return json.loads((self.state/'catalog.json').read_text(encoding='utf8'))
        def archive(): return [(self.state/name).exists() for name in ('rotation.zip','cache/pack.json')]
        (self.root/'maps/other.pms').write_bytes(map_bytes())
        self.loop(1)
        with_archive=catalog()
        self.assertEqual((archive(),with_archive['zip_bytes']>0),([True,True],True))
        self.assertEqual(self.loop(1,options=['--no-archive']),([],[0]))
        # the same catalog, of which the website lays out its own archive
        self.assertEqual((archive(),dict(catalog(),updated=0)),([False,False],dict(with_archive,zip_bytes=0,updated=0)))
        def between(n):
            self.loaded()
            if n<=7: self.queue(n,action='add' if n%2 else 'remove',name='other',revision='',not_before=1)
        # nothing to pack, nothing to wait for: the catalog follows every edit
        log,built=self.loop(9,between,['--no-archive'])
        self.assertEqual((log,built[:8]),([],list(range(8))))
        self.assertEqual([r['name'] for r in catalog()['rows']],['base','other'])
        self.assertNotEqual(catalog()['archive_id'],with_archive['archive_id'])
        self.loop(1)
        self.assertEqual(archive(),[True,True],'without the option it is back')

    def test_installed_files_reach_the_catalog_after_an_edit_that_did_not_come(self):
        archive=self.package([('maps/new.pms',map_bytes())])
        self.inspect(archive)
        def between(n):
            if n==1:
                self.queue(1,action='remove',name='base',revision='',not_before=2**40)
                self.queue(2,action='approve',ref=archive.stem,maps={'new':'files'})
            # the website takes the removal back
            if n==9: (self.state/'inbox'/('%032x.json'%1)).unlink()
        log,built=self.loop(12,between)
        self.assertEqual((log,built,self.answer(2)['status']),([],[0,9],'ok'))
        self.assertIn('new',json.loads((self.state/'catalog.json').read_text(encoding='utf8'))['installed'])

    def test_the_chat_goes_on_while_the_archive_is_packed(self):
        (self.root/'maps/other.pms').write_bytes(map_bytes())
        packed,seconds=[],iter(range(1000,2000))
        write=zipfile.ZipFile.write
        def one_file(z,path,name):
            if not packed:
                self.queue(1,action='add',name='other',revision='')
                self.queue(2,action='say',name='Ola',text='hello',at=int(time.time()))
            packed.append(len(list(self.worker.script.glob('webchat-*.txt'))))
            write(z,path,name)
        with patch('map_rotation.time.monotonic',lambda: next(seconds)), patch.object(zipfile.ZipFile,'write',one_file):
            self.worker.catalog()
        # the line went out between two files; the edit of the list waits for its turn
        self.assertEqual(packed,[0,1,1])
        self.assertIsNone(self.answer(1))
        self.assertEqual(rotation(self.root)[0],['base'])

    def test_one_bad_file_does_not_keep_the_rotation_from_the_website(self):
        for name in ('old','locked'): (self.root/'maps'/(name+'.pms')).write_bytes(map_bytes())
        (self.root/'mapslist.txt').write_text('base\nold\nlocked\n')
        os.utime(self.root/'maps/old.pms',(0,0))
        self.worker.scan()
        locked=(self.root/'maps/locked.pms',self.root/'textures/edges/a.png')
        opened=Path.open
        def refusing(path,*args,**kwargs):
            if path in locked: raise PermissionError(errno.EACCES,'Permission denied')
            return opened(path,*args,**kwargs)
        with patch.object(Path,'open',refusing): self.worker.catalog()
        rows=json.loads((self.state/'catalog.json').read_text(encoding='utf8'))['rows']
        self.assertEqual([r.get('error') for r in rows],[None,None,'Unreadable PMS'])
        self.assertEqual((rows[0]['missing'],rows[0]['members']),(['textures/edges/a.png'],['maps/base.pms','textures/a.png']))
        with zipfile.ZipFile(self.state/'rotation.zip') as z:
            self.assertEqual(set(z.namelist()),{'maps/base.pms','maps/old.pms','textures/a.png','mapslist_rotation.txt','missing-assets.txt'})
            self.assertEqual(z.getinfo('maps/old.pms').date_time[0],1980)

    def test_a_file_that_goes_while_the_archive_is_packed(self):
        (self.root/'maps/gone.pms').write_bytes(map_bytes())
        (self.root/'mapslist.txt').write_text('base\ngone\n')
        write=zipfile.ZipFile.write
        def one_file(z,path,name):
            (self.root/'maps/gone.pms').unlink(missing_ok=True)
            write(z,path,name)
        with patch.object(zipfile.ZipFile,'write',one_file): log,built=self.loop(8)
        # told once, and made without it 10 seconds later
        self.assertEqual((len(log),built),(1,[5]))
        self.assertRegex(log[0],r'^The archive of the rotation: .*: gone\.pms$')
        rows=json.loads((self.state/'catalog.json').read_text(encoding='utf8'))['rows']
        self.assertEqual([r.get('error') for r in rows],[None,'Missing PMS'])

    def test_a_full_disk_is_told_once_and_waited_for(self):
        import map_rotation
        (self.root/'maps/other.pms').write_bytes(map_bytes())
        self.worker.scan()
        self.worker.catalog()
        full,asked=[True],[]
        save=map_rotation.save
        def saving(path,obj):
            if full[0] and path.parent.name=='jobs': raise OSError(errno.ENOSPC,'No space left on device',str(path.parent/'tmp1'))
            save(path,obj)
        def usage(path):
            asked.append(path)
            return SimpleNamespace(free=0 if full[0] else 2**40)
        def between(n):
            self.loaded()
            if n==1: self.queue(1,action='add',name='other',revision='')
            if n==90: self.queue(2,action='say',name='Ola',text='hello',at=int(time.time()))
            if n==91: self.assertEqual(len(list(self.worker.script.glob('webchat-*.txt'))),1)
            if n==100:
                self.assertIsNone(self.answer(1))
                full[0]=False
        with patch('map_rotation.save',saving), patch('map_rotation.shutil.disk_usage',usage): log,built=self.loop(400,between)
        self.assertEqual(log,['The answers to the website: No space left on device (ENOSPC)',
                              'The archive of the rotation: Not enough room for a new archive (ENOSPC)'])
        # the job was done, though its answer came late: it did not stop the worker
        self.assertEqual((self.answer(1)['status'],rotation(self.root)[0]),('ok',['base','other']))
        self.assertLess(len(asked),12)
        self.assertEqual(json.loads((self.state/'catalog.json').read_text(encoding='utf8'))['revision'],rotation(self.root)[1])

    def test_what_a_killed_worker_left_and_old_answers_go(self):
        left=self.root/'maps'/(PREFIX+'x1')
        left.write_bytes(b'half a map')
        old=time.time()-8*86400
        for number,action in ((1,'verifymail'),(2,'add'),(3,'verifymail')):
            path=self.state/'jobs'/('%032x.json'%number)
            path.write_text(json.dumps(dict(status='ok',action=action)))
            if number<3: os.utime(path,(old,old))
        self.loop(1)
        self.assertFalse(left.exists())
        self.assertEqual([bool(self.answer(n)) for n in (1,2,3)],[False,True,True])

    def test_the_random_order_of_the_game_goes_to_the_website(self):
        told=self.state/'order.json'
        self.loop(1)
        self.assertFalse(told.exists())
        drawn=self.root/'mapslist_random.txt'
        drawn.write_bytes(b'second\r\nbase\r\nthird\r\n')
        os.utime(drawn,(1000,1000))
        self.loop(1)
        first=json.loads(told.read_text(encoding='utf8'))
        self.assertEqual((first['names'],first['at']),(['second','base','third'],1000))
        # the same worker writes it again only when the game draws anew, and takes it away with the file
        self.worker.order()
        told.write_text('{}')
        self.worker.order()
        self.assertEqual(told.read_text(),'{}')
        drawn.write_bytes(b'base\nsecond\n')
        self.worker.order()
        self.assertEqual(json.loads(told.read_text(encoding='utf8'))['names'],['base','second'])
        drawn.unlink()
        self.worker.order()
        self.assertFalse(told.exists())

    def test_names_with_characters_nobody_sees(self):
        for char in '\x85\x9f\u200e\u200f\u2028\u2029\u202e\u2066\u2069':
            self.assertFalse(component('x'+char+'y'),ascii(char))
        for name in ('zażółć gęślą','地図','x\u2014y'): self.assertTrue(component(name),ascii(name))
        # a list of older days that holds one keeps it whole
        (self.root/'mapslist.txt').write_bytes('base\r\nx\u2028y\nz\u0085z\r'.encode('utf8'))
        self.assertEqual(rotation(self.root)[0],['base','x\u2028y','z\u0085z'])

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

    def test_approvals_one_after_another(self):
        """The list of the website is as old as its page: each approval adds to the list as it is, after the edit before."""
        inbox=self.state/'inbox'
        _,rev,_=rotation(self.root)
        packages={name:self.package([('maps/'+name+'.pms',map_bytes()+bytes(8*i))],str(i)) for i,name in enumerate(('one','two','three'),1)}
        for path in packages.values(): self.assertEqual(self.inspect(path)['status'],'pending')
        now=time.time()
        def approve(token,name,choice,age):
            path=inbox/(token*32+'.json')
            path.write_text(json.dumps(dict(id=token*32,action='approve',ref=packages[name].stem,revision=rev,maps={name:choice},append=choice=='rotation')))
            os.utime(path,(now-age,now-age))
        def result(token):
            path=self.state/'jobs'/(token*32+'.json')
            return json.loads(path.read_text()) if path.exists() else None
        approve('a','one','rotation',30)
        approve('b','two','rotation',20)
        approve('c','three','files',10)
        self.worker.jobs()
        self.assertEqual((result('a')['status'],result('b'),result('c')['status']),('ok',None,'ok'))
        self.assertEqual(rotation(self.root)[0],['base','one'])
        self.assertTrue((self.root/'maps/three.pms').is_file())
        # a waiting approval is asked for every 2 seconds: its package is not checked each time
        with patch('map_rotation.inspect_zip',side_effect=AssertionError('checked while waiting')):
            self.assertFalse(self.worker.jobs())
        self.assertIsNone(result('b'))
        (self.worker.script/'rotation.ack').write_text('a'*32)
        self.worker.sync()
        self.assertTrue(self.worker.jobs())
        self.assertEqual(result('b')['status'],'ok')
        self.assertEqual(rotation(self.root)[0],['base','one','two'])
        # the game never answers: the approval gives up after a while and says why
        late=self.package([('maps/late.pms',map_bytes()+bytes(80))],'9')
        self.inspect(late)
        packages['late']=late
        approve('d','late','rotation',GAME_WAIT+60)
        self.worker.jobs()
        self.assertIn('acknowledge',result('d')['message'])
        self.assertEqual(self.review(late)['status'],'pending')

    def test_an_edit_by_hand_during_an_approval_is_noticed(self):
        path=self.package([('maps/new.pms',map_bytes())])
        self.inspect(path)
        scan=self.worker.scan
        def edited():
            (self.root/'mapslist.txt').write_text('base\nbase\n')
            scan()
        request=dict(action='approve',ref=path.stem,maps={'new':'rotation'},append=True)
        with patch.object(self.worker,'scan',edited),self.assertRaisesRegex(ValueError,'Rotation changed'):
            self.worker.apply(dict(request,id='2'*32))
        self.assertEqual((self.review(path)['status'],self.review(path)['installing']),('pending','2'*32))
        self.worker.apply(dict(request,id='3'*32))
        self.assertEqual(rotation(self.root)[0],['base','base','new'])
        self.assertEqual(self.review(path)['status'],'approved')

    def test_a_stopped_approval_goes_on_with_its_own_edit(self):
        path=self.package([('maps/new.pms',map_bytes())])
        self.inspect(path)
        save_review=self.worker.save_review
        def stopped(record,review):
            if review['status']=='approved': raise Killed()
            save_review(record,review)
        request=dict(action='approve',ref=path.stem,maps={'new':'rotation'},append=True)
        with patch.object(self.worker,'save_review',stopped),self.assertRaises(Killed): self.worker.apply(dict(request,id='2'*32))
        self.assertEqual(json.loads((self.state/'reload.json').read_text())['status'],'pending')
        # the game has not loaded that edit yet, but it is the one of this package: the next approval does not wait for it
        self.worker.apply(dict(request,id='3'*32))
        self.assertEqual((self.review(path)['status'],self.review(path)['decision']),('approved','3'*32))
        self.assertEqual(rotation(self.root)[0],['base','new'])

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
        self.assertEqual(list((self.state/'cache').glob('again-*')),[])

    def kill_twice(self,**job):
        """The job stops the worker at its first and at its second try; the next start of the worker follows."""
        (self.state/'inbox'/(job['id']+'.json')).write_text(json.dumps(job))
        for _ in range(2):
            with patch.object(Worker,'apply',side_effect=Killed), self.assertRaises(Killed):
                Worker(self.root,self.state).jobs()
            self.assertTrue((self.state/'inbox'/(job['id']+'.work')).is_file())
        self.worker.jobs()
        self.assertEqual([p.name for p in (self.state/'inbox').iterdir() if p.suffix!='.zip']+list((self.state/'cache').glob('again-*')),[])
        return json.loads((self.state/'jobs'/(job['id']+'.json')).read_text())

    def test_a_job_that_stops_the_worker_twice_is_given_up(self):
        for number,action in (('1','inspect'),('2','install')):
            with self.subTest(action=action):
                path=self.package([('maps/new.pms',map_bytes())],number)
                result=self.kill_twice(id=path.stem,action=action,ref=path.stem,maps={'new':'files'})
                self.assertEqual((result['status'],result['message']),('error','The worker was stopped twice while doing this'))
                self.assertFalse(path.exists())
                review=self.review(path)
                self.assertEqual((review['status'],review['error'],review['maps']),('invalid','The check was stopped twice',[]))
        self.assertFalse((self.root/'maps/new.pms').exists())
        # an approval keeps the package and its review: a moderator resumes a started installation
        path=self.package([('maps/new.pms',map_bytes())],'3')
        self.inspect(path)
        record=self.state/'reviews'/(path.stem+'.json')
        record.write_text(json.dumps(dict(self.review(path),installing='4'*32)))
        self.assertEqual(self.kill_twice(id='4'*32,action='approve',ref=path.stem)['status'],'error')
        self.assertEqual((self.review(path)['status'],self.review(path)['installing']),('pending','4'*32))
        self.worker.apply(dict(action='approve',id='5'*32,ref=path.stem))
        self.assertEqual(self.review(path)['status'],'approved')

    def test_a_file_longer_than_its_header_says_takes_no_memory(self):
        """The first bytes are the map the header promises, 100 MB of zeros follow: nobody unpacks them."""
        data,name=map_bytes(),b'maps/new.pms'
        packer=zlib.compressobj(9,zlib.DEFLATED,-15)
        packed=packer.compress(data)+b''.join(packer.compress(bytes(1<<20)) for _ in range(100))+packer.flush()
        sizes=struct.pack('<3I2H',zlib.crc32(data),len(packed),len(data),len(name),0)
        local=struct.pack('<4s5H',b'PK\3\4',20,0,8,0,33)+sizes+name+packed
        central=struct.pack('<4s6H',b'PK\1\2',20,20,0,8,0,33)+sizes+struct.pack('<3H2I',0,0,0,0,0)+name
        path=self.state/'inbox'/('1'*32+'.zip')
        path.write_bytes(local+central+struct.pack('<4s4H2IH',b'PK\5\6',0,0,1,1,len(central),len(local),0))
        tracemalloc.start()
        self.addCleanup(tracemalloc.stop)
        self.assertEqual(self.inspect(path)['status'],'pending')
        self.worker.apply(dict(action='approve',id='2'*32,ref=path.stem))
        self.assertLess(tracemalloc.get_traced_memory()[1],10<<20)
        self.assertEqual((self.root/'maps/new.pms').read_bytes(),data)

    def test_only_the_usual_ways_of_packing_are_read(self):
        # zipfile unpacks bzip2 and LZMA without a limit, whatever the header says
        self.assertEqual(self.inspect(self.package([('maps/stored.pms',map_bytes())],'1',zipfile.ZIP_STORED))['status'],'pending')
        for number,method in (('2',zipfile.ZIP_BZIP2),('3',zipfile.ZIP_LZMA)):
            path=self.package([('maps/new.pms',map_bytes())],number,method)
            with self.assertRaisesRegex(ValueError,'Unsupported ZIP compression'):
                self.worker.apply(dict(action='inspect',id=path.stem))
            self.assertEqual(self.review(path)['status'],'invalid')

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

    def test_web_chat_message_of_three_lines(self):
        """7.8.0: a message the website wrapped at its words is one file, a line of the game each; more than three
        lines, an empty or an overlong line, or a line break inside a line is dropped without a result."""
        script=self.root/'scripts/ZitroStats-Core'
        def queue(token,**job):
            job=dict(id=token*32,action='say',**job)
            (self.state/'inbox'/(token*32+'.json')).write_text(json.dumps(job),encoding='utf8')
        now=int(time.time())
        queue('a',name='Ala',lines=['Ala ma kota w dużym','lesie'],at=now)
        queue('b',name='Bad',lines=['one','two','three','four'],at=now)
        queue('c',name='Bad',lines=['one','  '],at=now)
        queue('d',name='Bad',lines=['x'*(WEBCHAT_LINE+1)],at=now)
        queue('e',name='Bad',lines=['line\nbreak'],at=now)
        queue('f',name='Bad',lines=[],at=now)
        self.worker.jobs()
        files=sorted(script.glob('webchat-*.txt'))
        self.assertEqual([f.read_bytes().decode('utf-8') for f in files],['Ala\nAla ma kota w dużym\nlesie\n'])
        self.assertEqual(list((self.state/'jobs').iterdir()),[])
        self.assertEqual(list((self.state/'inbox').iterdir()),[])

    def test_verify_mail_waits_for_the_answer_of_the_game(self):
        """7.8.0: the button of a verification e-mail: the request beside the library, the job waits in the inbox until
        the game answers and leaves the answer as its result; no answer within VERIFY_WAIT: 'timeout', the request
        taken back; a bad account or code: an error and no request."""
        script=self.root/'scripts/ZitroStats-Core'
        def queue(token,**job):
            (self.state/'inbox'/(token+'.json')).write_text(json.dumps(dict(id=token,action='verifymail',**job)),encoding='utf8')
        now=int(time.time())
        token='f'*32
        ask=script/('mailverify-%s.txt'%token)
        queue(token,account=69,code='ABCdef123456',at=now)
        self.worker.jobs()
        self.assertEqual(ask.read_text(encoding='ascii'),'69\nABCdef123456\n')
        self.assertTrue((self.state/'inbox'/(token+'.json')).is_file())
        self.assertFalse((self.state/'jobs'/(token+'.json')).exists())
        # the next pass before the game answered: the same request, still waiting
        self.worker.jobs()
        self.assertTrue(ask.is_file() and (self.state/'inbox'/(token+'.json')).is_file())
        # the game takes the request and answers
        ask.unlink()
        (script/('mailverify-%s.ans'%token)).write_text('verified\n')
        self.worker.jobs()
        result=json.loads((self.state/'jobs'/(token+'.json')).read_text(encoding='utf8'))
        self.assertEqual((result['status'],result['action'],result['answer']),('ok','verifymail','verified'))
        self.assertFalse((script/('mailverify-%s.ans'%token)).exists())
        self.assertEqual(list((self.state/'inbox').iterdir()),[])
        # a game that does not answer
        late='e'*32
        queue(late,account=5,code='abcd1234',at=now-VERIFY_WAIT-5)
        (script/('mailverify-%s.txt'%late)).write_text('5\nabcd1234\n')
        self.worker.jobs()
        self.assertFalse((script/('mailverify-%s.txt'%late)).exists())
        self.assertEqual(json.loads((self.state/'jobs'/(late+'.json')).read_text(encoding='utf8'))['answer'],'timeout')
        # an answer the worker does not know is 'busy'; a bad account or code is an error without a request
        odd='c'*32
        queue(odd,account=7,code='abcd1234',at=now)
        (script/('mailverify-%s.ans'%odd)).write_text('<b>\n')
        self.worker.jobs()
        self.assertEqual(json.loads((self.state/'jobs'/(odd+'.json')).read_text(encoding='utf8'))['answer'],'busy')
        for bad,job in (('d'*32,dict(account=0,code='abcd1234',at=now)),('b'*32,dict(account=8,code='ab/12345',at=now)),
                        ('a'*32,dict(account=True,code='abcd1234',at=now))):
            queue(bad,**job)
            self.worker.jobs()
            self.assertEqual(json.loads((self.state/'jobs'/(bad+'.json')).read_text(encoding='utf8'))['status'],'error')
            self.assertFalse((script/('mailverify-%s.txt'%bad)).exists())

    def test_newpass_waits_for_the_answer_of_the_game(self):
        """7.28.0: a new password from the website: seven lines beside the library (the account, what proves it, the new hash,
        its salt, the rounds, the length of the password), the answer of the game as the result; a request that is not
        whole is an error and leaves no file."""
        script=self.root/'scripts/ZitroStats-Core'
        now=int(time.time())
        whole=dict(account=69,code='ABCdef123456',hash='ab'*32,salt='cd'*16,iter=100000,len=9,at=now)
        def run(token,**job):
            (self.state/'inbox'/(token+'.json')).write_text(json.dumps(dict(id=token,action='newpass',**job)),encoding='utf8')
            self.worker.jobs()
            path=self.state/'jobs'/(token+'.json')
            return json.loads(path.read_text(encoding='utf8')) if path.exists() else None
        token='f'*32
        ask=script/('newpass-%s.txt'%token)
        self.assertIsNone(run(token,**whole))
        self.assertEqual(ask.read_text(encoding='ascii'),'\n'.join(['69','code','ABCdef123456','ab'*32,'cd'*16,'100000','9','']))
        for word,told in (('changed','changed'),('length 8 16','length 8 16'),('length 8 1600','busy'),('<b>','busy')):
            ask.unlink(missing_ok=True)
            (script/('newpass-%s.ans'%token)).write_text(word+'\n')
            result=run(token,**whole)
            self.assertEqual((result['status'],result['action'],result['answer']),('ok','newpass',told))
            (self.state/'jobs'/(token+'.json')).unlink()
        # from the account's page: the hash of the password of now in place of the code
        old={k:v for k,v in whole.items() if k!='code'}
        self.assertIsNone(run('e'*32,old='ef'*32,**old))
        self.assertEqual((script/('newpass-%s.txt'%('e'*32))).read_text(encoding='ascii').split('\n')[1:3],['old','ef'*32])
        # nobody answers: the question is taken back
        self.assertEqual(run('e'*32,old='ef'*32,**dict(old,at=now-VERIFY_WAIT-5))['answer'],'timeout')
        self.assertFalse((script/('newpass-%s.txt'%('e'*32))).exists())
        for n,change in enumerate((dict(account=0),dict(account=True),dict(code='a b'),dict(code=None),dict(hash='ab'*31),dict(hash='zz'*32),
                                   dict(hash='ab'*32+'\n'),dict(salt='cd'),dict(iter=0),dict(iter=3000000),dict(len=0),dict(at='now'))):
            bad='%032x'%(n+1)
            self.assertEqual(run(bad,**dict(whole,**change))['status'],'error',change)
            self.assertFalse((script/('newpass-%s.txt'%bad)).exists())

    def test_validation(self):
        bmp=io.BytesIO()
        Image.new('RGB',(16,16)).save(bmp,format='BMP')
        # A readable BMP header can still be followed by incomplete pixel data. The reason is worded, not Pillow's own.
        for cut in (-100,10):
            with self.assertRaisesRegex(ValueError,'^textures/a.bmp: Unreadable image$'):
                inspect_zip(self.package([('maps/new.pms',map_bytes().replace(b'a.png',b'a.bmp')),
                                          ('textures/a.bmp',bmp.getvalue()[:cut])]),self.worker.files)
        with self.assertRaisesRegex(ValueError,'^textures/a.bmp: Invalid image format or dimensions$'):
            inspect_zip(self.package([('maps/new.pms',map_bytes()),('textures/a.bmp',self.png.getvalue())]),self.worker.files)
        self.assertEqual(pms(map_bytes()+bytes(8),True)[0]['width'],50)
        cases=[
            [('maps/test.pms',b'Incomplete')],
            [('maps/test.pms',map_bytes()),('maps/Test.pms',map_bytes())],
            [('maps/test.pms',map_bytes()),('textures/a.png',b'not an image')]]
        for items in cases:
            with self.subTest(items=items[0][0]), self.assertRaises((ValueError,OSError)):
                inspect_zip(self.package(items),self.worker.files)
        # 7.17.1: a file that is no map and no game image is left out and listed, not a reason to refuse the package
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('src/readme.txt',b'x')]),self.worker.files)
        self.assertEqual((checked['skipped'],checked['skipped_total'],checked['changes']),(['src/readme.txt'],1,['maps/test.pms']))
        # 7.4.0: a file no map uses is listed and left out, not a reason to refuse the package
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('scenery-gfx/unused.png',self.png.getvalue())]),self.worker.files)
        self.assertEqual(checked['unused'],['scenery-gfx/unused.png'])
        self.assertEqual(checked['changes'],['maps/test.pms'])
        other=io.BytesIO()
        Image.new('RGB',(3,3),'green').save(other,format='PNG')
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('textures/a.png',other.getvalue())]),self.worker.files)
        self.assertEqual(checked['conflicts'],['textures/a.png'])
        # 7.5.2: an image of another size than the installed one is a conflict too (it was taken for the same one)
        bigger=io.BytesIO()
        Image.new('RGB',(40,40),'green').save(bigger,format='PNG')
        self.assertNotEqual(len(bigger.getvalue()),len(self.png.getvalue()))
        checked=inspect_zip(self.package([('maps/test.pms',map_bytes()),('textures/a.png',bigger.getvalue())]),self.worker.files)
        self.assertEqual((checked['conflicts'],checked['changes']),(['textures/a.png'],['maps/test.pms','textures/a.png']))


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

    def test_a_pack_of_map_packer_goes_in_as_it_is(self):
        # 7.17.1: Soldat_MapPack.zip of Map Packer: its lists, README and missing/ report are left out, folders count in
        # any letter case and under the pack's own folder, a map's extension becomes .pms, and the bytes after the
        # waypoints (which the game never reads) are cut at installation
        own=map_bytes().replace(b'a.png',b'b.png')
        tail=bytes(10)+struct.pack('<iii',8,112,5)+bytes(655)
        items=[('maps_crc32_Soldat_MapPack.txt',b'crc'),('mapslist_Soldat_MapPack.txt',b'Hydro\r\n'),
               ('missing/Hydro.txt',b'textures/b.png'),('README_PACK.txt',b'read me'),
               ('Soldat_MapPack/Maps/Hydro.PMS',own+tail),('Soldat_MapPack/Textures/b.png',self.png.getvalue())]
        archive=self.package(items)
        review=self.inspect(archive)
        self.assertEqual(review['status'],'pending')
        self.assertEqual([m['name'] for m in review['maps']],['Hydro'])
        self.assertEqual(review['maps'][0]['trailer'],len(tail))
        self.assertEqual(review['maps'][0]['files'],['maps/Hydro.pms','textures/b.png'])
        self.assertEqual(review['files']['maps/Hydro.pms']['zip'],'Soldat_MapPack/Maps/Hydro.PMS')
        self.assertEqual(review['files']['maps/Hydro.pms']['clean_bytes'],len(own))
        self.assertEqual(review['skipped'],['maps_crc32_Soldat_MapPack.txt','mapslist_Soldat_MapPack.txt','missing/Hydro.txt','README_PACK.txt'])
        self.worker.apply(dict(action='approve',id='2'*32,ref=archive.stem,maps={'Hydro':'rotation'},revision=rotation(self.root)[1]))
        self.assertEqual((self.root/'maps/Hydro.pms').read_bytes(),own)
        self.assertEqual((self.root/'textures/b.png').read_bytes(),self.png.getvalue())
        self.assertFalse((self.root/'Soldat_MapPack').exists())
        self.assertEqual(self.review(archive)['status'],'approved')
        # a short run of zeros after the waypoints stays as before; a name with backslashes and a PMS beside no folder go in
        self.assertEqual(clean_pms(map_bytes()+bytes(8))[0],map_bytes()+bytes(8))
        checked=inspect_zip(self.package([('Pack\\maps\\Back.pms',map_bytes()),('Solo.PMS',map_bytes())],'3'),self.worker.files)
        self.assertEqual(sorted(checked['files']),['maps/Back.pms','maps/Solo.pms'])
        # a ZIP of macOS: the files it adds are named like maps and images and are none
        checked=inspect_zip(self.package([('maps/Mac.pms',map_bytes()),('maps/._Mac.pms',b'x'),('__MACOSX/maps/._Mac.pms',b'x'),
                                          ('__macosx/textures/a.png',b'x')],'5'),self.worker.files)
        self.assertEqual((sorted(checked['files']),checked['skipped_total']),(['maps/Mac.pms'],3))
        # two files that would go to one place refuse the package and name it
        with self.assertRaisesRegex(ValueError,'Other/TWO.pms: Another file of the package goes to maps/TWO.pms'):
            inspect_zip(self.package([('maps/Two.pms',map_bytes()),('Other/TWO.pms',map_bytes())],'4'),self.worker.files)

    def test_a_refused_package_names_its_file_and_maps_and_leaves_the_list(self):
        # 7.17.1: the reason names the file, the review keeps the maps it found; the admin removes it (deduplicate) or
        # it goes by itself after a week (expire_reviews), and the receipt tells the sender it was refused
        first=self.package([('maps/good.pms',map_bytes()),('maps/broken.pms',b'Incomplete')])
        with self.assertRaises(ValueError):
            self.worker.apply(dict(action='inspect',id=first.stem))
        review=self.review(first)
        self.assertEqual(review['status'],'invalid')
        self.assertTrue(review['error'].startswith('maps/broken.pms: '),review['error'])
        self.assertEqual(review['found'],['broken','good'])
        self.worker.apply(dict(action='deduplicate',id='6'*32,ref=first.stem))
        self.assertFalse((self.state/'reviews'/(first.stem+'.json')).exists())
        self.assertEqual(json.loads((self.state/'jobs'/(first.stem+'.json')).read_text())['outcome'],'invalid_removed')
        second=self.package([('maps/x.pms',b'Incomplete')],'7')
        with self.assertRaises(ValueError):
            self.worker.apply(dict(action='inspect',id=second.stem))
        record=self.state/'reviews'/(second.stem+'.json')
        self.worker.expire_reviews()
        self.assertTrue(record.exists())
        old=time.time()-8*86400
        os.utime(record,(old,old))
        self.worker.expire_reviews()
        self.assertFalse(record.exists())
        # a package waiting for a decision never goes by itself; a duplicate, and one held since its maps were installed, do
        third=self.package([('maps/third.pms',map_bytes())],'8')
        self.assertEqual(self.inspect(third)['status'],'pending')
        twin=self.package([('maps/third.pms',map_bytes())],'9')
        self.assertEqual(self.inspect(twin)['status'],'duplicate')
        held=self.package([('maps/held.pms',map_bytes())],'a')
        self.assertEqual(self.inspect(held)['status'],'pending')
        self.worker.save_review(self.state/'reviews'/(held.stem+'.json'),dict(self.review(held),blocked_reason='installed'))
        left=lambda: [p.stem[0] for p in (third,twin,held) if (self.state/'reviews'/(p.stem+'.json')).exists()]
        self.worker.expire_reviews()
        self.assertEqual(left(),['8','9','a'])
        for p in (third,twin,held): os.utime(self.state/'reviews'/(p.stem+'.json'),(old,old))
        self.worker.expire_reviews()
        self.assertEqual(left(),['8'])
        self.assertTrue(third.is_file())
        self.assertFalse(held.exists())
        self.assertEqual(json.loads((self.state/'jobs'/(twin.stem+'.json')).read_text())['outcome'],'duplicate_removed')

    def test_each_map_of_a_package_has_its_own_decision(self):
        broken=map_bytes().replace(b'a.png',b'b.png')
        archive=self.package([('maps/one.pms',map_bytes()),('maps/two.pms',map_bytes()),('maps/three.pms',broken)])
        review=self.inspect(archive)
        # the map with a missing texture goes in only after the moderator confirms it (7.17.2), the others can go in
        self.assertEqual(review['status'],'pending')
        self.assertNotIn('blocked_reason',review)
        self.assertEqual({m['name']:bool(m['missing']) for m in review['maps']},{'one':False,'two':False,'three':True})
        _,rev,_=rotation(self.root)
        with self.assertRaisesRegex(ValueError,'Confirm installing maps with missing assets'):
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
        # 7.17.2: when the moderator confirmed the missing assets, the map goes in here too, without the file
        ref='7'*32
        with zipfile.ZipFile(other_state/'inbox'/(ref+'.zip'),'w') as z:
            z.writestr(*items[1])
        note=other.apply(dict(action='install',id=ref,ref=ref,maps={'two':'files'},confirm_missing=True))
        self.assertEqual((note['installed'],note['left'],note['kept']),(['two'],[],[]))
        self.assertTrue((other_root/'maps/two.pms').is_file())
        self.assertFalse((other_root/'textures/c.png').exists())
        self.assertEqual(rotation(other_root)[0],['base'])

    def approved(self,items,maps,token='1',**more):
        """A package of items, checked and let in with the decisions maps; the game has loaded the list after it."""
        archive=self.package(items,token)
        self.inspect(archive)
        self.worker.apply(dict(action='approve',id=token+'a'*31,ref=archive.stem,maps=maps,**more))
        self.loaded()
        self.worker.sync()
        return archive

    def uninstall(self,archive,token='f',**more):
        """Its removal: the game loads the list without its maps before their files go. Returns the answer."""
        job=dict(action='uninstall',id=token*32,ref=archive.stem,**more)
        for _ in range(3):
            try: return self.worker.apply(job)
            except Later:
                self.loaded()
                self.worker.sync()
        self.fail('It waits for ever')

    def there(self,*names):
        return [name for name in names if (self.root/name).exists()]

    def test_an_approved_package_goes_with_its_maps(self):
        image=lambda color: (lambda out: (Image.new('RGB',(2,2),color).save(out,format='PNG'),out.getvalue())[1])(io.BytesIO())
        items=[('maps/one.pms',scenery_map([b'own.png',b'both.png'],[b'old.png'],b'b.png')),('maps/two.pms',map_bytes()+bytes(4)),
               ('maps/three.pms',map_bytes()+bytes(8)),('textures/b.png',image('red')),('textures/edges/b.png',image('green')),
               ('scenery-gfx/own.png',image('yellow')),('scenery-gfx/both.png',image('white'))]
        archive=self.approved(items,{'one':'rotation','two':'files','three':'skip'})
        brought=[name for name,_ in items if name!='maps/three.pms']
        self.assertEqual(self.there(*brought),brought)
        # a map that came later names one of its images, though no prop shows it
        (self.root/'maps/later.pms').write_bytes(scenery_map([],[b'BOTH.bmp']))
        job=dict(action='uninstall',id='f'*32,ref=archive.stem)
        with self.assertRaisesRegex(Later,'acknowledge'): self.worker.apply(job)
        # the list first: until the game has loaded it every file stays
        self.assertEqual(rotation(self.root)[0],['base'])
        with self.assertRaises(Later): self.worker.apply(job)
        self.assertEqual(self.there(*brought),brought)
        self.loaded()
        self.worker.sync()
        answer=self.worker.apply(job)
        self.assertEqual((answer['removed'],answer['back'],answer['kept']),(['one','two'],[],[]))
        self.assertEqual(self.there(*brought),['scenery-gfx/both.png'])
        self.assertTrue(self.there('maps/base.pms','textures/a.png','textures/edges/a.png')==['maps/base.pms','textures/a.png','textures/edges/a.png'])
        review=self.review(archive)
        self.assertEqual((review['status'],review['removed']['kept']),('removed',{'scenery-gfx/both.png':'map'}))
        self.assertEqual(review['decisions'],{'one':'removed','two':'removed','three':'skip'})
        self.assertEqual(review['removed']['files'],['maps/one.pms','maps/two.pms','scenery-gfx/own.png','textures/b.png','textures/edges/b.png'])
        # asked twice it says the same, another removal has nothing to do
        self.assertEqual(self.worker.apply(job),answer)
        with self.assertRaisesRegex(ValueError,'Only an approved package'): self.worker.apply(dict(job,id='e'*32))
        # what went is a package again
        kept=self.state/'removed'/(archive.stem+'.zip')
        shutil.copy(kept,self.state/'inbox'/('2'*32+'.zip'))
        again=self.inspect(self.state/'inbox'/('2'*32+'.zip'))
        self.assertEqual((again['status'],[m['name'] for m in again['maps']],again['changes']),('pending',['one','two'],review['removed']['files']))
        # for a month
        self.worker.forget_answers()
        self.assertTrue(kept.exists())
        os.utime(kept,(time.time()-REMOVED_DAYS*86400-5,)*2)
        self.worker.forget_answers()
        self.assertFalse(kept.exists())

    def test_one_map_of_a_package_goes_and_the_others_stay(self):
        """Then another one: what both named goes with the last of them, and one archive holds everything that went."""
        items=[('maps/one.pms',scenery_map([b'own.png',b'both.png'])),('maps/two.pms',scenery_map([b'both.png'])+bytes(4)),('maps/base.pms',map_bytes()+bytes(2)),
               ('scenery-gfx/own.png',self.png.getvalue()),('scenery-gfx/both.png',self.png.getvalue())]
        archive=self.approved(items,{'one':'rotation','two':'rotation','base':'files'},confirm_updates=True)
        for wrong in ([],['nobody'],'one'):
            with self.assertRaises(ValueError): self.uninstall(archive,maps=wrong)
        self.assertEqual(self.uninstall(archive,maps=['one','nobody']),dict(message='Removed: one',removed=['one'],back=[],kept=[]))
        review=self.review(archive)
        self.assertEqual((review['status'],review['decisions']),('approved',{'one':'removed','two':'rotation','base':'files'}))
        self.assertEqual((review['removed']['files'],review['removed']['kept']),(['maps/one.pms','scenery-gfx/own.png'],{'scenery-gfx/both.png':'map'}))
        self.assertEqual(rotation(self.root)[0],['base','two'])
        # a map that went already is not removed again
        with self.assertRaisesRegex(ValueError,'no maps to remove'): self.uninstall(archive,'e',maps=['one'])
        self.assertEqual(self.uninstall(archive,'d',maps=['two'])['removed'],['two'])
        self.assertEqual(self.review(archive)['status'],'approved')
        self.assertEqual(self.uninstall(archive,'c')['back'],['base'])
        review=self.review(archive)
        self.assertEqual((review['status'],review['decisions']),('removed',{'one':'removed','two':'removed','base':'back'}))
        self.assertEqual((review['removed']['files'],review['removed']['kept']),(['maps/one.pms','maps/two.pms','scenery-gfx/both.png','scenery-gfx/own.png'],{}))
        with zipfile.ZipFile(self.state/'removed'/(archive.stem+'.zip')) as z:
            self.assertEqual({name:z.read(name) for name in z.namelist()},dict(items))
        self.assertEqual((self.root/'maps/base.pms').read_bytes(),map_bytes())

    def test_a_removal_leaves_what_is_not_of_the_package(self):
        original,updated=map_bytes(),map_bytes()+bytes(2)
        (self.root/'maps/here.pms').write_bytes(original+bytes(6))
        self.worker.scan()
        items=[('maps/base.pms',updated),('maps/here.pms',original+bytes(6)),('maps/hand.pms',original+bytes(8)),('maps/gone.pms',original+bytes(10)),
               ('maps/same.pms',original+bytes(12))]
        first=self.approved(items,{'base':'files','here':'rotation','hand':'rotation','gone':'rotation','same':'rotation'},confirm_updates=True)
        # another approved package holds one of the maps too (it was checked before the first was let in)
        other=json.loads((self.state/'reviews'/(first.stem+'.json')).read_text())
        other.update(id='3'*32,decisions={'same':'files'})
        (self.state/'reviews'/('3'*32+'.json')).write_text(json.dumps(other))
        (self.root/'maps/hand.pms').write_bytes(original+bytes(20))
        (self.root/'maps/gone.pms').unlink()
        self.worker.scan()
        answer=self.uninstall(first)
        self.assertEqual((answer['removed'],answer['back'],sorted(answer['kept'])),(['gone'],['base'],['hand','here','same']))
        self.assertEqual(self.review(first)['removed']['kept'],{'maps/hand.pms':'changed','maps/here.pms':'before','maps/same.pms':'package'})
        self.assertEqual((self.root/'maps/base.pms').read_bytes(),original)
        self.assertEqual(self.there('maps/hand.pms','maps/here.pms','maps/same.pms'),['maps/hand.pms','maps/here.pms','maps/same.pms'])
        # a map whose file is gone leaves the list; one that stays keeps its place
        self.assertEqual(rotation(self.root)[0],['base','here','hand','same'])

    def test_a_removal_keeps_a_map_whose_earlier_version_is_lost_and_the_last_map_of_the_list(self):
        archive=self.approved([('maps/base.pms',map_bytes()+bytes(2))],{'base':'files'},confirm_updates=True)
        for path in (self.state/'cache/map-backups').iterdir(): path.unlink()
        self.assertEqual(self.uninstall(archive)['kept'],['base'])
        self.assertEqual(self.review(archive)['removed']['kept'],{'maps/base.pms':'backup'})
        archive=self.approved([('maps/only.pms',map_bytes()+bytes(4))],{'only':'rotation'},'2')
        self.worker.change(dict(action='replace',id='4'*32,revision=rotation(self.root)[1]),['only'])
        self.loaded()
        self.worker.sync()
        with self.assertRaisesRegex(ValueError,'1 to 20000 maps'): self.uninstall(archive,'e')
        self.assertEqual((self.there('maps/only.pms'),self.review(archive)['status']),(['maps/only.pms'],'approved'))

    def test_a_stopped_removal_goes_on(self):
        items=[('maps/new.pms',map_bytes().replace(b'a.png',b'b.png')),('textures/b.png',self.png.getvalue()),('maps/base.pms',map_bytes()+bytes(2))]
        archive=self.approved(items,{'new':'files','base':'files'},confirm_updates=True)
        unlink=Path.unlink
        def stop(path,missing_ok=False):
            if path==self.root/'textures/b.png': raise OSError('Interrupted removal')
            unlink(path,missing_ok=missing_ok)
        with patch.object(Path,'unlink',stop), self.assertRaisesRegex(OSError,'Interrupted removal'): self.uninstall(archive)
        self.assertEqual(self.there(*(name for name,_ in items)),['textures/b.png','maps/base.pms'])
        self.assertEqual(self.review(archive)['status'],'approved')
        answer=self.uninstall(archive,'e')
        self.assertEqual((answer['removed'],answer['back'],answer['kept']),(['new'],['base'],[]))
        self.assertEqual(self.there('maps/new.pms','textures/b.png'),[])
        self.assertEqual((self.root/'maps/base.pms').read_bytes(),map_bytes())
        self.assertEqual(self.review(archive)['removed']['files'],['maps/new.pms','textures/b.png'])
        with zipfile.ZipFile(self.state/'removed'/(archive.stem+'.zip')) as z:
            self.assertEqual({name:z.read(name) for name in z.namelist()},dict(items))
        # a map nobody can read may need an image of the package: all of them stay
        items=[('maps/last.pms',map_bytes().replace(b'a.png',b'c.png')),('textures/c.png',self.png.getvalue())]
        archive=self.approved(items,{'last':'files'},'3')
        def unread(path):
            if path==self.root/'maps/base.pms': raise PermissionError(errno.EACCES,'Permission denied',str(path))
            return image_names(path)
        with patch('map_rotation.image_names',unread), self.assertRaisesRegex(ValueError,r'No file was removed, this one cannot be read: maps/base\.pms - Permission denied'):
            self.uninstall(archive)
        self.assertEqual(self.there(*(name for name,_ in items)),['maps/last.pms','textures/c.png'])
        # no archive, no removal
        archive=self.approved([('maps/next.pms',map_bytes()+bytes(4))],{'next':'files'},'2')
        with patch('map_rotation.zipfile.ZipFile',side_effect=OSError(errno.ENOSPC,'No space left')), self.assertRaises(OSError): self.uninstall(archive)
        self.assertEqual((self.there('maps/next.pms'),self.review(archive)['decisions']),(['maps/next.pms'],{'next':'files'}))

    def test_the_images_of_a_map_are_read_without_its_polygons(self):
        for data in (map_bytes(),scenery_map([b'tree.png',b'rock.bmp']),scenery_map([],[b'old.gif'],b'')):
            (self.root/'maps/x.pms').write_bytes(data)
            names=image_names(self.root/'maps/x.pms')
            self.assertEqual(sorted(d for d in names if d!=('scenery-gfx','old.gif')),pms(data)[1])
        self.assertEqual(names,[('scenery-gfx','old.gif')])
        for damaged in (data[:60],data[:-70],data[:88]+b'\xff'*8+data[96:],b''):
            (self.root/'maps/x.pms').write_bytes(damaged)
            with self.assertRaises(ValueError): image_names(self.root/'maps/x.pms')

    def test_a_map_with_a_missing_asset_goes_in_after_a_look(self):
        # 7.17.2: the moderator saw the missing texture and chose the map all the same: it goes in without the file
        archive=self.package([('maps/lone.pms',map_bytes().replace(b'a.png',b'b.png'))])
        review=self.inspect(archive)
        self.assertEqual((review['status'],review['maps'][0]['missing'],review['maps'][0]['files']),('pending',['textures/b.png'],['maps/lone.pms']))
        _,rev,_=rotation(self.root)
        with self.assertRaisesRegex(ValueError,'Confirm installing maps with missing assets'):
            self.worker.apply(dict(action='approve',id='2'*32,ref=archive.stem,revision=rev,maps={'lone':'rotation'}))
        self.assertNotIn('installing',self.review(archive))
        self.worker.apply(dict(action='approve',id='3'*32,ref=archive.stem,revision=rev,maps={'lone':'rotation'},confirm_missing=True))
        self.assertTrue((self.root/'maps/lone.pms').is_file())
        self.assertFalse((self.root/'textures/b.png').exists())
        self.assertEqual(rotation(self.root)[0],['base','lone'])
        self.assertEqual((self.review(archive)['status'],self.review(archive)['decisions']),('approved',{'lone':'rotation'}))
        self.assertFalse(archive.exists())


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


class ShareTests(unittest.TestCase):
    """7.5.2: the shared map files of two games of one machine (tools/map_share.py)."""

    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.base=Path(tmp.name)
        self.png=io.BytesIO()
        Image.new('RGB',(2,2),'blue').save(self.png,format='PNG')
        self.games,self.workers={},{}
        for sid in (1,2):
            root=self.base/('game%d'%sid)
            for folder in ('maps','textures','textures/edges','scenery-gfx','scripts/ZitroStats-Core'):
                (root/folder).mkdir(parents=True,exist_ok=True)
            (root/'maps/base.pms').write_bytes(map_bytes())
            (root/'textures/a.png').write_bytes(self.png.getvalue())
            (root/'textures/edges/a.png').write_bytes(self.png.getvalue())
            (root/'mapslist.txt').write_text('base\n')
            self.games[sid]=root
        try:
            os.link(self.games[1]/'maps/base.pms',self.base/'probe')
            os.unlink(self.base/'probe')
        except OSError:
            self.skipTest('no hard links on this file system')
        # 7.5.4: the files of a test are new; the lead's wait for files that may still be uploading is a test of its own
        fresh=patch('map_share.FRESH',0)
        fresh.start()
        self.addCleanup(fresh.stop)
        for sid in (1,2):
            worker=Worker(self.games[sid],self.base/'exchange'/str(sid))
            worker.scan()
            write_identity(worker)
            self.workers[sid]=worker

    def share(self,sid,**job):
        return self.workers[sid].apply(dict(action='share',id='0'*32,**job))

    def both(self):
        for sid in (1,2): self.share(sid,op='set',lead=1,shared=[1,2])

    def run_task(self,sid,op):
        note=self.share(sid,op=op)
        share=self.workers[sid].share
        for _ in range(500):
            if not share.step(): break
        return note,share.task()

    def same(self,a,b):
        return os.path.samefile(a,b)

    def leftovers(self,root):
        return [p.name for folder in ('maps','textures','textures/edges','scenery-gfx') for p in (root/folder).iterdir() if p.name.startswith(PREFIX)]

    def test_a_check_counts_and_a_linking_replaces_only_this_servers_identical_files(self):
        g1,g2=self.games[1],self.games[2]
        (g1/'maps/same.pms').write_bytes(map_bytes()+b'x')
        (g2/'maps/same.pms').write_bytes(map_bytes()+b'x')
        (g1/'maps/other.pms').write_bytes(map_bytes()+b'1')
        (g2/'maps/other.pms').write_bytes(map_bytes()+b'2')
        (g2/'maps/mine.pms').write_bytes(map_bytes())
        (g1/'maps/empty.pms').write_bytes(b'')
        (g2/'maps/empty.pms').write_bytes(b'')
        (g2/'maps/notes.txt').write_text('not a map')
        self.assertIn('lead',self.share(1,op='set',lead=1,shared=[1,2])['message'])
        self.assertIn('server 1',self.share(2,op='set',lead=1,shared=[1,2])['message'])
        self.assertEqual(self.workers[1].share.data['role'],'lead')
        self.assertTrue(self.workers[2].share.data['peers']['1']['ok'])
        # 7.5.4: the lead's check counts the files only another shared server has, and changes nothing
        note,task=self.run_task(1,'check')
        self.assertIn('the other shared servers: 7 files',note['message'])
        self.assertEqual((task['status'],task['role'],task['missing'],task['adopted'],task['have'],task['total']),('done','lead',1,0,6,7))
        self.assertFalse((g1/'maps/mine.pms').exists())
        self.assertFalse(self.workers[1].share.take_rebuild())
        _,task=self.run_task(2,'check')
        self.assertEqual(task['status'],'done')
        self.assertEqual((task['same'],task['conflicts'],task['only'],task['skipped'],task['linked'],task['total']),(4,1,1,1,0,7))
        self.assertGreater(task['same_bytes'],0)
        self.assertFalse(self.same(g1/'maps/same.pms',g2/'maps/same.pms'))
        self.assertFalse(self.workers[2].share.take_rebuild())
        with patch('map_share.COOLDOWN',0):
            _,task=self.run_task(2,'link')
        self.assertEqual(task['status'],'done')
        self.assertEqual((task['linked'],task['conflicts'],task['only']),(4,1,1))
        self.assertGreater(task['freed'],0)
        for rel in ('maps/same.pms','maps/base.pms','textures/a.png','textures/edges/a.png'):
            self.assertTrue(self.same(g1/rel,g2/rel),rel)
        self.assertFalse(self.same(g1/'maps/other.pms',g2/'maps/other.pms'))
        self.assertEqual((g2/'maps/other.pms').read_bytes(),map_bytes()+b'2')
        self.assertEqual((g1/'maps/same.pms').read_bytes(),map_bytes()+b'x')
        self.assertTrue(self.workers[2].share.take_rebuild())
        self.assertFalse(self.workers[2].share.take_rebuild())
        self.assertEqual(self.leftovers(g2),[])
        saved=json.loads((self.base/'exchange/2/share.json').read_text(encoding='utf8'))
        self.assertEqual((saved['task']['status'],saved['task']['linked']),('done',4))
        # again: what is identical is linked already
        with patch('map_share.COOLDOWN',0):
            _,task=self.run_task(2,'check')
        self.assertEqual((task['linked_before'],task['same']),(4,0))
        # a task right after another waits in the inbox for the pause
        with self.assertRaises(Later):
            self.share(2,op='check')
        # 7.5.4: the lead's linking takes in the file only server 2 has: the lead's folders hold every file
        with patch('map_share.COOLDOWN',0):
            _,task=self.run_task(1,'link')
        self.assertEqual((task['status'],task['adopted'],task['have'],task['errors']),('done',1,6,0))
        self.assertTrue(self.same(g1/'maps/mine.pms',g2/'maps/mine.pms'))
        self.assertFalse((g1/'maps/notes.txt').exists())
        self.assertTrue(self.workers[1].share.take_rebuild())
        self.assertEqual(self.leftovers(g1),[])
        with patch('map_share.COOLDOWN',0):
            _,task=self.run_task(2,'check')
        self.assertEqual((task['linked_before'],task['only']),(5,0))

    def test_a_task_goes_on_over_passes_and_after_a_restart(self):
        self.both()
        with patch('map_share.READ_BUDGET',1):
            self.share(2,op='link')
            share=self.workers[2].share
            self.assertTrue(share.step())
            self.assertEqual((share.task()['done'],share.task()['after']),(1,'base.pms'))
            share.store()
            again=Worker(self.games[2],self.base/'exchange/2')
            passes=0
            while again.share.step(): passes+=1
        self.assertGreaterEqual(passes,3)
        self.assertEqual((again.share.task()['status'],again.share.task()['linked']),('done',3))
        for rel in ('maps/base.pms','textures/a.png','textures/edges/a.png'):
            self.assertTrue(self.same(self.games[1]/rel,self.games[2]/rel),rel)

    def test_a_setting_names_servers_by_their_ids_and_checks_them(self):
        for bad in ([1,'2'],[1,True],[0,2],'1,2',[1,2]*40):
            with self.assertRaises(ValueError): self.share(2,op='set',lead=1,shared=bad)
        with self.assertRaisesRegex(ValueError,'lowest ID'): self.share(2,op='set',lead=2,shared=[1,2])
        # a server alone shares nothing
        self.assertEqual(self.share(2,op='set',lead=None,shared=[2])['message'],'Own map files')
        with self.assertRaisesRegex(ValueError,'not shared'): self.share(2,op='check')
        info=self.base/'exchange/1/worker.json'
        data=json.loads(info.read_text(encoding='utf8'))
        self.assertEqual((data['sid'],data['version'],data['game']),(1,'7.5.4',str(self.games[1])))
        info.write_text(json.dumps(dict(data,version='7.5.1')))
        self.assertIn('needs version 7.5.2',self.share(2,op='set',lead=1,shared=[1,2])['message'])
        self.assertFalse(self.workers[2].share.data['peers']['1']['ok'])
        with self.assertRaisesRegex(ValueError,'needs version'): self.share(2,op='check')
        info.write_text(json.dumps(dict(data,game=str(self.games[2]))))
        self.assertIn('the game of this server',self.share(2,op='set',lead=1,shared=[1,2])['message'])
        info.write_text(json.dumps(dict(data,sid=3)))
        self.assertIn('names another server',self.share(2,op='set',lead=1,shared=[1,2])['message'])
        info.unlink()
        self.assertIn('has not started',self.share(2,op='set',lead=1,shared=[1,2])['message'])
        self.assertIn('no exchange directory',self.share(2,op='set',lead=2,shared=[2,7])['message'])
        other=Worker(self.games[2],self.base/'exchange'/'second')
        with self.assertRaisesRegex(ValueError,'not named by its server ID'):
            other.apply(dict(action='share',op='set',lead=1,shared=[1,2]))
        with self.assertRaisesRegex(ValueError,'Invalid share'): self.share(2,op='drop')

    def test_a_file_replaced_after_its_comparison_is_not_linked(self):
        self.both()
        share=self.workers[2].share
        own,other=self.games[2]/'maps/base.pms',self.games[1]/'maps/base.pms'
        ost,lst=os.lstat(own),os.lstat(other)
        _,equal,lfst=share.compare(own,ost,other,lst)
        self.assertTrue(equal)
        fresh=self.games[1]/'maps/fresh.tmp'
        fresh.write_bytes(map_bytes()+b'new')
        os.replace(fresh,other)
        self.assertIsNone(share.link(own,ost,other,lfst))
        self.assertEqual(own.read_bytes(),map_bytes())
        self.assertFalse(self.same(own,other))
        self.assertEqual(self.leftovers(self.games[2]),[])
        # this server's file changed after its comparison
        own.write_bytes(map_bytes()+b'new')
        ost,lst=os.lstat(own),os.lstat(other)
        _,equal,lfst=share.compare(own,ost,other,lst)
        self.assertTrue(equal)
        os.utime(own,ns=(ost.st_atime_ns,ost.st_mtime_ns+10**9))
        self.assertIsNone(share.link(own,ost,other,lfst))
        self.assertFalse(self.same(own,other))
        self.assertEqual(self.leftovers(self.games[2]),[])

    def test_an_error_ends_the_task_and_the_worker_goes_on(self):
        self.both()
        share=self.workers[2].share
        # the probe: no link at all into this game
        with patch('map_share.os.link',side_effect=OSError(errno.EXDEV,'Invalid cross-device link')):
            self.share(2,op='link')
        self.assertEqual(share.task()['status'],'failed')
        self.assertIn('cannot be linked here',share.task()['message'])
        self.assertIn('EXDEV',share.task()['message'])
        self.assertFalse(share.step())
        # in the middle: an error after which nothing can be linked ends the task
        with patch('map_share.COOLDOWN',0):
            self.share(2,op='link')
        with patch.object(share,'link',side_effect=OSError(errno.ENOSPC,'No space left on device')):
            self.assertTrue(share.step())
        self.assertEqual(share.task()['status'],'failed')
        self.assertIn('ENOSPC',share.task()['message'])
        # 7.5.4: nothing was linked, so nothing is rebuilt
        self.assertFalse(share.take_rebuild())
        # a task that failed does not start again with the worker
        again=Worker(self.games[2],self.base/'exchange/2')
        self.assertEqual(again.share.task()['status'],'failed')
        self.assertFalse(again.share.step())
        # an error of one file is counted and the task goes on
        with patch('map_share.COOLDOWN',0):
            self.share(2,op='check')
        calls=[]
        real=share.compare
        def flaky(*args):
            calls.append(1)
            if len(calls)==1: raise PermissionError(errno.EACCES,'Permission denied')
            return real(*args)
        with patch.object(share,'compare',side_effect=flaky):
            while share.step(): pass
        self.assertEqual((share.task()['status'],share.task()['errors'],share.task()['same']),('done',1,2))
        self.assertIn('maps/base.pms: Permission denied',share.task()['reasons'][0])
        # stop
        with patch('map_share.COOLDOWN',0):
            self.share(2,op='check')
        self.assertEqual(self.share(2,op='stop')['message'],'Stopped')
        self.assertEqual(share.task()['status'],'stopped')
        self.assertEqual(self.share(2,op='stop')['message'],'Nothing runs')

    def test_a_package_installed_here_is_linked_to_the_file_a_shared_server_has(self):
        self.both()
        red=io.BytesIO()
        Image.new('RGB',(2,2),'red').save(red,format='PNG')
        items=[('maps/one.pms',map_bytes().replace(b'a.png',b'b.png')),('textures/b.png',red.getvalue())]
        for sid in (1,2):
            ref=str(sid)*32
            with zipfile.ZipFile(self.base/'exchange'/str(sid)/'inbox'/(ref+'.zip'),'w') as z:
                for name,data in items: z.writestr(name,data)
            note=self.workers[sid].apply(dict(action='install',id=ref,ref=ref,maps={'one':'files'},origin=3-sid))
            self.assertEqual(note['installed'],['one'])
        for rel,data in items:
            self.assertTrue(self.same(self.games[1]/rel,self.games[2]/rel),rel)
            self.assertEqual((self.games[2]/rel).read_bytes(),data)
        self.assertEqual(self.leftovers(self.games[2]),[])
        # own files: a copy
        self.share(2,op='set',lead=None,shared=[])
        ref='3'*32
        with zipfile.ZipFile(self.base/'exchange/2/inbox'/(ref+'.zip'),'w') as z:
            z.writestr('maps/two.pms',map_bytes())
        (self.games[1]/'maps/two.pms').write_bytes(map_bytes())
        self.workers[2].apply(dict(action='install',id=ref,ref=ref,maps={'two':'files'},origin=1))
        self.assertFalse(self.same(self.games[1]/'maps/two.pms',self.games[2]/'maps/two.pms'))

    def test_a_replaced_map_is_replaced_on_every_shared_server(self):
        self.both()
        self.run_task(2,'link')
        moved=bytearray(map_bytes())
        struct.pack_into('<f',moved,92,5)
        for sid in (1,2):
            ref=str(sid)*32
            with zipfile.ZipFile(self.base/'exchange'/str(sid)/'inbox'/(ref+'.zip'),'w') as z:
                z.writestr('maps/base.pms',bytes(moved))
                z.writestr('maps/new.pms',map_bytes())
            note=self.workers[sid].apply(dict(action='install',id=ref,ref=ref,maps={'base':'files','new':'files'},confirm_updates=True))
            self.assertEqual((note['installed'],note['kept']),(['base','new'],[]))
            backups=[p.read_bytes() for p in (self.base/'exchange'/str(sid)/'cache/map-backups').iterdir()]
            self.assertEqual(backups,[map_bytes()])
        self.assertEqual((self.games[2]/'maps/base.pms').read_bytes(),bytes(moved))
        for rel in ('maps/base.pms','maps/new.pms'): self.assertTrue(self.same(self.games[1]/rel,self.games[2]/rel),rel)

    def test_a_package_goes_from_the_shared_servers_the_lead_last(self):
        self.both()
        items=[('maps/one.pms',map_bytes().replace(b'a.png',b'b.png')),('textures/b.png',self.image('red')),('maps/two.pms',map_bytes()+bytes(4))]
        refs={sid:str(sid)*32 for sid in (1,2)}
        for sid,ref in refs.items():
            with zipfile.ZipFile(self.base/'exchange'/str(sid)/'inbox'/(ref+'.zip'),'w') as z:
                for name,data in items: z.writestr(name,data)
            self.workers[sid].apply(dict(action='install',id=ref,ref=ref,maps={'one':'files','two':'files'},origin=3-sid))
        # the member needs the texture for a map of its own, and has two.pms from somewhere else since
        (self.games[2]/'maps/mine.pms').write_bytes(items[0][1]+bytes(4))
        (self.games[2]/'maps/two.pms').unlink()
        (self.games[2]/'maps/two.pms').write_bytes(map_bytes()+bytes(9))
        copy='c'*32
        waiting=self.base/'exchange/2/inbox'/(copy+'.json')
        waiting.write_text(json.dumps(dict(id=copy,action='uninstall',ref=refs[2])))
        job=dict(action='uninstall',id='d'*32,ref=refs[1],after=[[2,copy]])
        for name in (waiting,waiting.with_suffix('.work')):
            if name!=waiting: waiting.rename(name)
            with self.assertRaisesRegex(Later,'other servers'): self.workers[1].apply(job)
        self.workers[2].jobs()
        self.assertEqual(json.loads((self.base/'exchange/2/jobs'/(copy+'.json')).read_text())['removed'],['one'])
        answer=self.workers[1].apply(job)
        self.assertEqual((answer['removed'],answer['kept']),(['one'],['two']))
        review=json.loads((self.base/'exchange/1/reviews'/(refs[1]+'.json')).read_text())
        self.assertEqual(review['removed']['kept'],{'maps/two.pms':'shared','textures/b.png':'shared'})
        self.assertEqual([(sid,name) for sid in (1,2) for name,_ in items if (self.games[sid]/name).exists()],
                         [(1,'textures/b.png'),(1,'maps/two.pms'),(2,'textures/b.png'),(2,'maps/two.pms')])

    def test_worker_json_is_written_only_by_the_worker_that_holds_the_lock(self):
        import map_rotation
        state=self.base/'exchange'/'3'
        Worker(self.games[2],state)
        lock=(state/'cache/worker.lock').open('a+b')
        self.addCleanup(lock.close)
        if os.name=='nt':
            import msvcrt
            lock.seek(0)
            msvcrt.locking(lock.fileno(),msvcrt.LK_NBLCK,1)
        else:
            import fcntl
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        argv=['map_rotation.py','--game',str(self.games[2]),'--exchange',str(state),'--once']
        with patch.object(sys,'argv',argv):
            with self.assertRaises(OSError): map_rotation.main()
        self.assertFalse((state/'worker.json').exists())
        if os.name=='nt':
            lock.seek(0)
            msvcrt.locking(lock.fileno(),msvcrt.LK_UNLCK,1)
        else:
            fcntl.flock(lock,fcntl.LOCK_UN)
        with patch.object(sys,'argv',argv):
            map_rotation.main()
        info=json.loads((state/'worker.json').read_text(encoding='utf8'))
        self.assertEqual((info['sid'],info['version'],info['actions']),(3,'7.5.4',['share']))

    def test_a_job_queued_before_a_stop_does_not_start_after_it(self):
        self.both()
        share=self.workers[2].share
        _,task=self.run_task(2,'check')
        self.assertEqual(task['status'],'done')
        # a linking queued right after: it waits in the inbox for the pause, the admin presses Stop meanwhile
        with self.assertRaises(Later):
            self.share(2,op='link',lead=1,queued_ms=1000)
        self.assertEqual(self.share(2,op='stop',queued_ms=2000)['message'],'Nothing runs')
        with patch('map_share.COOLDOWN',0):
            self.assertEqual(self.share(2,op='link',lead=1,queued_ms=1000)['message'],'Stopped from the panel before it started')
            self.assertEqual(share.task()['op'],'check')
            self.assertFalse(self.same(self.games[1]/'maps/base.pms',self.games[2]/'maps/base.pms'))
            # one queued after the stop starts
            self.assertIn('Linking',self.share(2,op='link',lead=1,queued_ms=3000)['message'])
        self.assertTrue(share.running())
        again=Worker(self.games[2],self.base/'exchange/2')
        self.assertEqual(again.share.data['stopped_ms'],2000)

    def test_a_setting_older_than_the_one_in_force_is_left_out(self):
        for sid in (1,2): self.share(sid,op='set',lead=1,shared=[1,2],rev=5)
        share=self.workers[2].share
        self.assertIn('older setting',self.share(2,op='set',lead=None,shared=[],rev=4)['message'])
        self.assertEqual((share.data['role'],share.data['rev']),('member',5))
        # the same setting sent again by the website is taken
        self.assertIn('server 1',self.share(2,op='set',lead=1,shared=[1,2],rev=5)['message'])
        for bad in ('6',True,-1):
            with self.assertRaisesRegex(ValueError,'Invalid revision'): self.share(2,op='set',lead=1,shared=[1,2],rev=bad)
        # a check for another lead than the one of this worker's setting
        with self.assertRaisesRegex(ValueError,'another lead server'): self.share(2,op='check',lead=3)
        self.assertFalse(share.running())
        self.assertIn('Checking',self.share(2,op='check',lead=1)['message'])
        self.assertEqual(self.share(2,op='set',lead=None,shared=[],rev=6)['message'],'Own map files')
        self.assertEqual((share.task()['status'],share.task()['message']),('stopped','The setting changed'))

    def test_a_full_disk_does_not_stop_the_worker(self):
        self.both()
        share=self.workers[2].share
        full=OSError(errno.ENOSPC,'No space left on device')
        # a task whose start cannot be saved does not run, a setting that cannot be saved is not in force
        with patch('map_share.save',side_effect=full):
            with self.assertRaises(OSError): self.share(2,op='check')
            self.assertFalse(share.running())
            with self.assertRaises(OSError): self.share(2,op='set',lead=None,shared=[])
        self.assertEqual(share.data['role'],'member')
        # a running task goes on; its state is saved once the disk takes it again
        self.share(2,op='check')
        with patch('map_share.save',side_effect=full):
            while share.step(): pass
        self.assertEqual(share.task()['status'],'done')
        self.assertTrue(share.dirty)
        saved=json.loads((self.base/'exchange/2/share.json').read_text(encoding='utf8'))
        self.assertEqual(saved['task']['status'],'running')
        self.assertFalse(share.step())
        self.assertFalse(share.dirty)
        saved=json.loads((self.base/'exchange/2/share.json').read_text(encoding='utf8'))
        self.assertEqual(saved['task']['status'],'done')

    def test_the_worker_loop_goes_on_after_a_problem_of_the_shared_files(self):
        import map_rotation
        import map_share
        state=self.base/'exchange'/'4'
        argv=['map_rotation.py','--game',str(self.games[2]),'--exchange',str(state),'--once']
        with patch.object(sys,'argv',argv), patch.object(map_share.Share,'step',side_effect=RuntimeError('broken')), \
             patch('map_rotation.write_identity',side_effect=OSError(errno.ENOSPC,'No space left on device')), \
             patch('sys.stderr',new_callable=io.StringIO) as err:
            map_rotation.main()
        self.assertIn('Shared map files: broken',err.getvalue())
        self.assertIn('worker.json not written yet',err.getvalue())
        self.assertFalse((state/'worker.json').exists())
        self.assertTrue((state/'catalog.json').exists())

    def test_the_probe_takes_a_file_this_user_may_link(self):
        self.both()
        share=self.workers[2].share
        lead=self.games[1]
        # files of another user in the lead's folder (Linux: fs.protected_hardlinks refuses a link to them)
        for i in range(6): (lead/('maps/a%d.pms'%i)).write_bytes(map_bytes()+bytes([i]))
        foreign={os.lstat(p).st_ino for p in (lead/'maps').iterdir() if p.name!='base.pms'}
        real_link,owner=os.link,share.owner_ok
        def link(src,dst,*args,**kwargs):
            if os.lstat(src).st_ino in foreign: raise PermissionError(errno.EPERM,'Operation not permitted')
            return real_link(src,dst,*args,**kwargs)
        with patch('map_share.os.link',side_effect=link), patch.object(share,'owner_ok',side_effect=lambda st: st.st_ino not in foreign and owner(st)):
            self.assertIn('Checking',self.share(2,op='check')['message'])
            while share.step(): pass
        self.assertEqual((share.task()['status'],share.task()['same']),('done',3))

    def test_a_server_whose_worker_started_after_the_setting_counts(self):
        (self.base/'exchange/1/worker.json').unlink()
        self.both()
        share=self.workers[2].share
        self.assertFalse(share.data['peers']['1']['ok'])
        write_identity(self.workers[1])
        # an installation links to it at once
        ref='5'*32
        (self.games[1]/'maps/late.pms').write_bytes(map_bytes())
        with zipfile.ZipFile(self.base/'exchange/2/inbox'/(ref+'.zip'),'w') as z:
            z.writestr('maps/late.pms',map_bytes())
        self.workers[2].apply(dict(action='install',id=ref,ref=ref,maps={'late':'files'},origin=1))
        self.assertTrue(self.same(self.games[1]/'maps/late.pms',self.games[2]/'maps/late.pms'))
        # and the card learns it at a pass while nothing runs
        with patch('map_share.PEERS_EVERY',0):
            self.assertFalse(share.step())
        self.assertTrue(share.data['peers']['1']['ok'])
        self.assertEqual(share.data['problems'],[])
        saved=json.loads((self.base/'exchange/2/share.json').read_text(encoding='utf8'))
        self.assertTrue(saved['peers']['1']['ok'])

    @unittest.skipIf(os.name=='nt','symbolic links of folders: a POSIX file system')
    def test_a_folder_reached_through_a_symbolic_link_is_left_alone(self):
        self.both()
        g1,g2=self.games[1],self.games[2]
        # this server's textures: a link to a folder outside the game (textures/edges is reached through it too)
        outside=self.base/'outside'
        shutil.move(str(g2/'textures'),str(outside))
        os.symlink(outside,g2/'textures')
        _,task=self.run_task(2,'link')
        self.assertEqual((task['status'],task['linked'],task['total']),('done',1,1))
        self.assertTrue(self.same(g1/'maps/base.pms',g2/'maps/base.pms'))
        self.assertFalse(self.same(g1/'textures/a.png',outside/'a.png'))
        self.assertFalse(self.same(g1/'textures/edges/a.png',outside/'edges/a.png'))
        # the lead's textures reached through a link: none of this server's textures is linked to them
        os.unlink(g2/'textures')
        shutil.move(str(outside),str(g2/'textures'))
        elsewhere=self.base/'elsewhere'
        shutil.move(str(g1/'textures'),str(elsewhere))
        os.symlink(elsewhere,g1/'textures')
        with patch('map_share.COOLDOWN',0):
            _,task=self.run_task(2,'link')
        self.assertEqual((task['status'],task['skipped'],task['linked'],task['linked_before']),('done',2,0,1))
        self.assertFalse(self.same(elsewhere/'a.png',g2/'textures/a.png'))
        self.assertFalse(self.same(elsewhere/'edges/a.png',g2/'textures/edges/a.png'))

    @unittest.skipIf(os.name=='nt','names in other letters and symbolic links: a POSIX file system')
    def test_names_in_other_letters_and_symbolic_links_are_left_alone(self):
        self.both()
        (self.games[1]/'maps/Case.pms').write_bytes(b'same')
        (self.games[2]/'maps/case.pms').write_bytes(b'same')
        os.symlink(self.games[2]/'maps/base.pms',self.games[2]/'maps/alias.pms')
        (self.games[1]/'maps/alias.pms').write_bytes(map_bytes())
        _,task=self.run_task(2,'link')
        self.assertEqual((task['linked'],task['only'],task['skipped']),(3,1,1))
        self.assertFalse(self.same(self.games[1]/'maps/Case.pms',self.games[2]/'maps/case.pms'))
        self.assertTrue((self.games[2]/'maps/alias.pms').is_symlink())

    def image(self,color):
        data=io.BytesIO()
        Image.new('RGB',(2,2),color).save(data,format='PNG')
        return data.getvalue()

    def settle(self,limit=6):
        """7.5.4: looks of both servers until neither starts a task; how many tasks each started."""
        runs={1:0,2:0}
        for _ in range(limit):
            started=False
            for sid in (1,2):
                share=self.workers[sid].share
                share.auto_due=0
                share.auto()
                if share.running():
                    started=True
                    runs[sid]+=1
                    self.assertTrue(share.task()['auto'])
                    while share.running(): share.step()
            if not started: return runs
        self.fail('the automatic linking does not settle: %r'%runs)

    def test_the_lead_holds_every_file_and_a_deletion_follows_the_role(self):
        """7.5.4: the lead takes in what only a member has; a member's deletion stays, the lead's comes back."""
        self.both()
        g1,g2=self.games[1],self.games[2]
        (g2/'maps/mine.pms').write_bytes(map_bytes()+b'm')
        (g2/'textures/b.png').write_bytes(self.image('red'))
        note,task=self.run_task(1,'link')
        self.assertIn('Linking the files of the other shared servers',note['message'])
        self.assertEqual((task['status'],task['adopted'],task['errors']),('done',2,0))
        for rel in ('maps/mine.pms','textures/b.png'): self.assertTrue(self.same(g1/rel,g2/rel),rel)
        self.assertEqual(self.leftovers(g1),[])
        with patch('map_share.COOLDOWN',0):
            # a member that deletes a file does not get it back, the lead keeps it
            (g2/'maps/mine.pms').unlink()
            self.run_task(2,'link')
            _,task=self.run_task(1,'link')
            self.assertEqual(task['adopted'],0)
            self.assertFalse((g2/'maps/mine.pms').exists())
            self.assertEqual((g1/'maps/mine.pms').read_bytes(),map_bytes()+b'm')
            # the lead that deletes a file a member still has takes it in again
            (g1/'textures/b.png').unlink()
            _,task=self.run_task(1,'link')
        self.assertEqual(task['adopted'],1)
        self.assertTrue(self.same(g1/'textures/b.png',g2/'textures/b.png'))

    def test_the_lead_waits_for_new_files_and_leaves_out_its_names_in_other_letters(self):
        self.both()
        g1,g2=self.games[1],self.games[2]
        lead=self.workers[1].share
        (g2/'maps/new.pms').write_bytes(map_bytes()+b'n')
        (g1/'maps/other.pms').write_bytes(map_bytes()+b'1')
        (g2/'maps/OTHER.pms').write_bytes(map_bytes()+b'2')
        # a file that may still be uploading waits; the next look runs again
        with patch('map_share.FRESH',3600):
            _,task=self.run_task(1,'link')
        self.assertEqual((task['fresh'],task['case'],task['adopted']),(1,1,0))
        self.assertFalse((g1/'maps/new.pms').exists())
        self.assertIsNone(lead.data['seen'])
        with patch('map_share.COOLDOWN',0):
            lead.auto_due=0
            lead.auto()
            self.assertTrue(lead.running())
            while lead.running(): lead.step()
        self.assertEqual((lead.task()['adopted'],lead.task()['case']),(1,1))
        self.assertTrue(self.same(g1/'maps/new.pms',g2/'maps/new.pms'))
        self.assertEqual(sorted(p.name for p in (g1/'maps').iterdir() if p.name.lower()=='other.pms'),['other.pms'])
        self.assertEqual((g1/'maps/other.pms').read_bytes(),map_bytes()+b'1')

    def test_the_linking_starts_by_itself_and_a_stop_pauses_it(self):
        """7.5.4: a new setting links at the next look, a file that comes later as well; a stop from the panel pauses
        the automatic linking until a linking from the panel."""
        self.both()
        g1,g2=self.games[1],self.games[2]
        lead,member=self.workers[1].share,self.workers[2].share
        (g2/'maps/mine.pms').write_bytes(map_bytes()+b'm')
        # not before the time of a look
        self.assertFalse(member.step())
        self.assertFalse(member.running())
        with patch('map_share.COOLDOWN',0):
            # the look of the worker's loop: the new setting starts a linking
            member.auto_due=0
            self.assertFalse(member.step())
            self.assertTrue(member.running() and member.task()['auto'])
            while member.running(): member.step()
            runs=self.settle()
            self.assertLessEqual(max(runs.values()),2)
            for rel in ('maps/base.pms','maps/mine.pms','textures/a.png','textures/edges/a.png'):
                self.assertTrue(self.same(g1/rel,g2/rel),rel)
            self.assertEqual(self.settle(),{1:0,2:0})
            # a file that comes later on the member: the lead takes it in by itself
            (g2/'textures/c.png').write_bytes(self.image('green'))
            runs=self.settle()
            self.assertGreaterEqual(runs[1],1)
            self.assertTrue(self.same(g1/'textures/c.png',g2/'textures/c.png'))
            self.assertTrue(self.workers[1].share.take_rebuild())
            # a stop from the panel pauses it, over a restart too
            self.assertEqual(self.share(1,op='stop',queued_ms=5000)['message'],'Nothing runs')
            (g2/'maps/later.pms').write_bytes(map_bytes()+b'l')
            self.assertEqual(self.settle()[1],0)
            self.assertFalse((g1/'maps/later.pms').exists())
            self.assertTrue(Worker(g1,self.base/'exchange/1').share.data['auto_paused'])
            # a linking from the panel ends the pause
            _,task=self.run_task(1,'link')
            self.assertFalse(task['auto'])
            self.assertNotIn('auto_paused',lead.data)
            self.assertTrue(self.same(g1/'maps/later.pms',g2/'maps/later.pms'))
            self.assertLessEqual(max(self.settle().values()),2)
            self.assertEqual(self.settle(),{1:0,2:0})


class CommandsTests(unittest.TestCase):
    """7.30.0: the commands of the game typed in the chat of the website (tools/map_rotation.py Commands)."""

    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.game=Path(tmp.name)/'game'
        self.state=Path(tmp.name)/'exchange'
        self.homes={}
        for script,folder in (('zs','ZitroStats-Core'),('af','AntiFake-Extended')):
            self.homes[script]=self.game/'scripts'/folder
            self.homes[script].mkdir(parents=True)
            self.write(self.homes[script]/'webcmd.json',dict(v=1,script=script,level=1,commands=[]))
        self.state.mkdir()
        self.lane=Commands(self.game,self.state)
        self.lane.step()

    @staticmethod
    def write(path,value):
        path.write_text(value if isinstance(value,str) else json.dumps(value),encoding='utf-8')

    def ask(self,n,**more):
        """A request as the website writes it; its number."""
        name='%032x'%n
        self.write(self.state/'commands'/(name+'.json'),dict(dict(to='zs',text='!top 2',name='Zoë',key='ab'*16,viewer=69,admin=False,ctx={'public':True}),**more))
        return name

    def out(self,name):
        path=self.state/'commands'/(name+'.out')
        return json.loads(path.read_text(encoding='utf-8')) if path.is_file() else None

    def test_a_command_goes_to_its_script_and_the_answer_comes_back(self):
        first,second=self.ask(1),self.ask(2,to='af',text='/visits 7d',admin=True,viewer=0,page=3)
        self.lane.step()
        self.assertEqual(list((self.state/'commands').glob('*')),[])
        lines=(self.homes['zs']/('webcmd-%s.txt'%first)).read_text(encoding='utf-8').split('\n')
        self.assertEqual(lines[:2]+lines[3:],['1','player','69','ab'*16,'Zoë','!top 2','',''])
        self.assertLess(abs(int(lines[2])-time.time()),5)
        # 7.31.0: the page of the list
        theirs=(self.homes['af']/('webcmd-%s.txt'%second)).read_text(encoding='utf-8').split('\n')
        self.assertEqual([theirs[1]]+theirs[6:],['admin','/visits 7d','3',''])
        # 7.32.0: a moderator's command says so to ZitroStats, which keeps the limits of a moderator; AntiFake has none
        for n,(script,more,kind) in enumerate((('zs',dict(admin=True,mod=True),'moderator'),('af',dict(admin=True,mod=True),'admin'),
                                               ('zs',dict(admin=True,mod='yes'),'admin'),('zs',dict(admin=False,mod=True),'player')),11):
            name=self.ask(n,to=script,text='/kick x',**more)
            self.lane.step()
            path=self.homes[script]/('webcmd-%s.txt'%name)
            self.assertEqual(path.read_text(encoding='utf-8').split('\n')[1],kind,(script,more))
            path.unlink()
            self.write(self.homes[script]/('webcmd-%s.ans'%name),dict(v=1,state='ok',lines=[]))
            self.lane.step()
        # the game takes the request away and writes the answer; the note of the website goes back with it
        for script,name in (('zs',first),('af',second)):
            (self.homes[script]/('webcmd-%s.txt'%name)).unlink()
            self.write(self.homes[script]/('webcmd-%s.ans'%name),dict(v=1,state='ok',lines=[['ffffff',script+' ąę']]))
        self.lane.step()
        self.assertEqual(self.out(first),dict(v=1,state='ok',lines=[['ffffff','zs ąę']],ctx={'public':True}))
        self.assertEqual(self.out(second)['lines'],[['ffffff','af ąę']])
        self.assertEqual([list(home.glob('webcmd-*')) for home in self.homes.values()],[[],[]])
        self.assertEqual(self.lane.waiting,{})

    def test_the_lists_follow_the_scripts(self):
        shown=lambda: {path.name:json.loads(path.read_text())['level'] for path in self.state.glob('webcmd-*.json')}
        self.assertEqual(shown(),{'webcmd-zs.json':1,'webcmd-af.json':1})
        # another setting in the game writes another list; a script that went takes its list along
        self.write(self.homes['zs']/'webcmd.json',dict(v=1,script='zs',level=2,commands=[[]]))
        (self.homes['af']/'webcmd.json').unlink()
        self.lane.lists()
        self.assertEqual(shown(),{'webcmd-zs.json':2})
        # neither a broken list nor one of an unknown script counts
        self.write(self.homes['zs']/'webcmd.json','{')
        self.write(self.homes['af']/'webcmd.json',dict(script='../x'))
        self.lane.lists()
        self.assertEqual(shown(),{})
        name=self.ask(1)
        self.lane.step()
        self.assertEqual(self.out(name),dict(state='none',ctx={'public':True}))

    def test_a_request_that_is_none_is_refused_at_once(self):
        wrong=[dict(text='!top\n/ban x'),dict(text='top'),dict(text='/'),dict(text='!'+'x'*200),dict(name='a\tb'),dict(key='AB'*16),dict(viewer='69'),dict(viewer=-1),dict(viewer=True)]
        names=[self.ask(n,**job) for n,job in enumerate(wrong,1)]
        broken=self.ask(90)
        self.write(self.state/'commands'/(broken+'.json'),'{"to":')
        self.write(self.state/'commands/other name.json','{}')
        self.lane.step()
        self.assertEqual([self.out(name)['state'] for name in names+[broken]],['failed']*(len(wrong)+1))
        self.assertEqual(sorted(path.suffix for path in (self.state/'commands').iterdir()),['.out']*(len(wrong)+1))
        self.assertEqual(list(self.homes['zs'].glob('webcmd-*')),[])

    def test_a_game_that_says_nothing_does_not_run_the_command_later(self):
        with patch.object(Commands,'WAIT',0):
            name=self.ask(1)
            self.lane.step()
            self.lane.step()
        self.assertEqual(self.out(name),dict(state='timeout',ctx={'public':True}))
        self.assertEqual(list(self.homes['zs'].glob('webcmd-*')),[])
        # nobody waits any more for a request that lay there while the worker was off
        late=self.ask(2)
        os.utime(self.state/'commands'/(late+'.json'),(time.time()-60,)*2)
        self.lane.step()
        self.assertEqual((self.out(late),list(self.homes['zs'].glob('webcmd-*'))),(None,[]))
        # an answer that is none
        for n,answer in ((3,'{"v":'),(4,'[]')):
            name=self.ask(n)
            self.lane.step()
            self.write(self.homes['zs']/('webcmd-%s.ans'%name),answer)
            self.lane.step()
            self.assertEqual(self.out(name)['state'],'failed')

    def test_only_so_many_commands_at_once_and_nothing_stays_behind(self):
        names=[self.ask(n) for n in range(1,Commands.MOST+4)]
        self.lane.step()
        self.assertEqual((len(self.lane.waiting),len(list((self.state/'commands').glob('*.json')))),(Commands.MOST,3))
        self.write(self.homes['zs']/('webcmd-%s.ans'%names[0]),dict(state='ok'))
        self.lane.step()
        self.lane.step()
        self.assertEqual((len(self.lane.waiting),len(list((self.state/'commands').glob('*.json')))),(Commands.MOST,2))
        # an answer nobody came for, and one the game wrote before the worker was started again
        lost=self.homes['zs']/('webcmd-%s.ans'%('f'*32))
        self.write(lost,'{}')
        for path in (lost,self.state/'commands'/(names[0]+'.out')): os.utime(path,(time.time()-Commands.KEEP-5,)*2)
        self.lane.tidy()
        self.assertEqual((lost.exists(),self.out(names[0])),(False,None))


if __name__=='__main__':
    unittest.main()
