"""Index one Soldat installation, build its download and process reviewed submissions."""
import argparse
import errno
import io
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import sys
import tempfile
import threading
import time
import zipfile
from map_assets import FOLDERS, ExportWarning, clean_pms, component, dependency_files, file_hash, files_at, image_names, inspect_zip, pms, read_entry, require
# the shared map files of the servers of one machine (Later lives there: a job of the shared files waits too)
from map_share import PREFIX, Later, Share, write_identity
from map_share import reason as short_reason

TOKEN = re.compile('[a-f0-9]{32}')
# how long an add or a due removal waits in the inbox for the game to load the preceding edit (seconds)
GAME_WAIT = 600
# how long the archive of the rotation waits at most while more edits of the list are on their way (seconds)
BUILD_WAIT = 120
# the jobs that edit the list or install maps, and the ones that go stale within a minute
EDITS = ('add', 'remove', 'replace', 'approve', 'install', 'uninstall')
URGENT = ('say', 'verifymail', 'newpass')
# a line of the website's chat older than this (seconds) is dropped: after a pause of the worker the game
# does not get a burst of old lines; at most WEBCHAT_PENDING lines wait for the game to say them
WEBCHAT_FRESH = 60
WEBCHAT_PENDING = 64
# a message of the website's chat is at most this many lines in the game (the website wraps it at its words),
# each at most WEBCHAT_LINE characters
WEBCHAT_LINES = 3
WEBCHAT_LINE = 250
# the button of a verification e-mail: the game's answers, and how long the game has to give one (seconds)
VERIFY_ANSWERS = ('verified', 'wrong', 'locked', 'expired', 'none', 'unknown', 'busy')
NEWPASS_ANSWERS = ('changed', 'wrong', 'locked', 'expired', 'none', 'unknown', 'busy')
NEWPASS_LENGTH = re.compile('length [0-9]{1,2} [0-9]{1,2}')
HEX = re.compile('[0-9a-f]+')
VERIFY_WAIT = 60
VERIFY_CODE = re.compile('[A-Za-z0-9]{4,64}')
# the decisions about a map of an approved package that put it on the server
INSTALLED = ('rotation', 'files')
# how long the files of a removed package are kept (days)
REMOVED_DAYS = 30


def digest(data):
    return hashlib.sha256(data).hexdigest()


def doc(path, default=None):
    return json.loads(path.read_text(encoding='utf8')) if path.exists() else default


def atomic(path, data, mode=0o640, prefix=None, sync=True):
    fd, name=tempfile.mkstemp(dir=path.parent,prefix=prefix)
    try:
        with os.fdopen(fd,'wb') as f:
            f.write(data)
            if sync:
                f.flush()
                os.fsync(f.fileno())
        os.chmod(name,mode)
        os.replace(name,path)
    finally:
        Path(name).unlink(missing_ok=True)


def save(path, obj):
    atomic(path,json.dumps(obj,ensure_ascii=False,separators=(',',':')).encode())


def decode_rotation(data):
    require(len(data)<=1048576,'Rotation exceeds 1 MiB')
    try:
        txt=data.decode('utf-8-sig')
        encoding='utf-8'
    except UnicodeDecodeError:
        txt=data.decode('cp1252')
        encoding='cp1252'
    # not splitlines(): it also cuts at characters that a name may hold (a list of older days, component() of map_assets)
    return [s.strip() for s in re.split('\r\n|\r|\n',txt) if s.strip()], digest(data), encoding


def rotation(root):
    return decode_rotation((root/'mapslist.txt').read_bytes())


def manifest(files):
    """The names, sizes and digests of a package's files as they were sent (a review keeps more of each map)."""
    return {name: (item['bytes'], item['sha256']) for name, item in files.items()}


def change_fingerprint(result):
    changes = sorted((name.casefold(), result['files'][name]['sha256']) for name in result['changes'])
    return digest(json.dumps(changes, ensure_ascii=False, separators=(',', ':')).encode())


SUBMISSION_ERRORS = {
    'installed': 'All submitted files are already installed.',
    'pending': 'The same changes are already awaiting review.',
    'conflict': 'A submitted file conflicts with an installed file.',
}


class Commands(threading.Thread):
    """The commands typed in the chat of the website, in a lane of their own: somebody waits for every answer, and the rest
    of the work may take minutes. The website leaves <exchange>/commands/<id>.json. The script that has the command (its
    folder holds webcmd.json, the list of its commands) gets it as webcmd-<id>.txt and answers in webcmd-<id>.ans; the
    answer goes back as <exchange>/commands/<id>.out with what the website noted for itself ("ctx"), the lists as
    <exchange>/webcmd-<script>.json. A request is taken away before it is given to the game, so no command runs twice."""

    SCRIPTS=('zs','af')
    WAIT=12             # the game has this long for an answer (seconds)
    FRESH=20            # a request older than this is thrown away: nobody waits for it any more
    KEEP=120            # an answer nobody came for goes after this many seconds
    MOST=16             # commands in the hands of the game at once
    LIST=524288         # the largest list and the largest answer (bytes)

    def __init__(self,root,state):
        super().__init__(name='commands',daemon=True)
        self.scripts=root/'scripts'
        self.state=state
        self.box=state/'commands'
        self.homes={}       # script -> (the stamp of its list, its folder)
        self.waiting={}     # id -> (the folder of the script, until when, the note of the website)
        self.listed=self.tidied=None
        self.told=None
        self.box.mkdir(parents=True,exist_ok=True)
        # the website writes here as into the inbox
        if os.name!='nt' and stat.S_IMODE(self.box.stat().st_mode)!=0o2770: os.chmod(self.box,0o2770)

    def lists(self):
        found={}
        for path in sorted(self.scripts.glob('*/webcmd.json')):
            try:
                info=path.stat()
                stamp=(str(path),info.st_mtime_ns,info.st_size)
                name=next((n for n,(s,_) in self.homes.items() if s==stamp),None)
                if name is None:
                    if info.st_size>self.LIST: continue
                    data=path.read_bytes()
                    name=json.loads(data).get('script')
                    if name not in self.SCRIPTS or name in found: continue
                    atomic(self.state/('webcmd-%s.json'%name),data,sync=False)
            except (OSError,ValueError,AttributeError): continue
            found[name]=(stamp,path.parent)
        for name in self.SCRIPTS:
            if name not in found: (self.state/('webcmd-%s.json'%name)).unlink(missing_ok=True)
        self.homes=found

    def answer(self,name,result,ctx=None):
        atomic(self.box/(name+'.out'),json.dumps(dict(result,ctx=ctx),ensure_ascii=False,separators=(',',':')).encode(),sync=False)

    def send(self,name,job):
        """Gives a request to the script; what is wrong with it is its answer at once."""
        text,who,key,viewer,ctx=(job.get(k) for k in ('text','name','key','viewer','ctx'))
        page=job.get('page',0)
        if not (isinstance(text,str) and 2<=len(text)<=200 and text[0] in '!/' and text.isprintable()
                and isinstance(who,str) and len(who)<=80 and (who=='' or who.isprintable())
                and isinstance(key,str) and TOKEN.fullmatch(key) and type(viewer) is int and 0<=viewer<2**31
                and type(page) is int and 0<=page<10**6):
            return self.answer(name,dict(state='failed'),ctx)
        home=self.homes.get(job.get('to'))
        if home is None: return self.answer(name,dict(state='none'),ctx)
        # the last line: a page of the list the command shows
        # an admin's command of a moderator: ZitroStats keeps its limits (no ban over a week, nothing against an admin)
        kind='player' if job.get('admin') is not True else 'moderator' if job.get('mod') is True and job.get('to')=='zs' else 'admin'
        lines=['1',kind,str(int(time.time())),str(viewer),key,who,text,str(page or ''),'']
        atomic(home[1]/('webcmd-%s.txt'%name),'\n'.join(lines).encode(),mode=0o600,sync=False)
        self.waiting[name]=(home[1],time.monotonic()+self.WAIT,ctx)

    def take(self):
        for path in sorted(self.box.glob('*.json'))[:max(0,self.MOST-len(self.waiting))]:
            try:
                old=time.time()-path.stat().st_mtime>self.FRESH
                job=json.loads(path.read_bytes()[:8192])
            except (OSError,ValueError): old,job=False,None
            path.unlink(missing_ok=True)
            if old or not TOKEN.fullmatch(path.stem): continue
            if isinstance(job,dict): self.send(path.stem,job)
            else: self.answer(path.stem,dict(state='failed'))

    def collect(self):
        for name,(home,until,ctx) in list(self.waiting.items()):
            path=home/('webcmd-%s.ans'%name)
            try: raw=path.read_bytes()
            except OSError:
                if time.monotonic()<until: continue
                (home/('webcmd-%s.txt'%name)).unlink(missing_ok=True)
                result=dict(state='timeout')
            else:
                path.unlink(missing_ok=True)
                try: result=json.loads(raw) if len(raw)<=self.LIST else None
                except ValueError: result=None
                if not isinstance(result,dict): result=dict(state='failed')
            del self.waiting[name]
            self.answer(name,result,ctx)

    def tidy(self):
        """The answers nobody came for: here, and those of the game from before a restart of this worker."""
        late=time.time()-self.KEEP
        for folder,mask in [(self.box,'*')]+[(home,'webcmd-*.ans') for _,home in self.homes.values()]:
            for path in folder.glob(mask):
                try:
                    if path.stat().st_mtime<late: path.unlink(missing_ok=True)
                except OSError: pass

    def step(self):
        now=time.monotonic()
        if self.listed is None or now-self.listed>=2:
            self.lists()
            self.listed=now
        if self.tidied is None or now-self.tidied>=30:
            self.tidy()
            self.tidied=now
        self.take()
        self.collect()

    def run(self):
        while True:
            try: self.step()
            except Exception as exc:
                if self.told is None or time.monotonic()-self.told>=300:
                    print('The commands of the website: %s'%exc,file=sys.stderr,flush=True)
                    self.told=time.monotonic()
                time.sleep(1)
            time.sleep(.05 if self.waiting else .15)


class Worker:
    def __init__(self,root,state,archive=True):
        self.root=root
        self.state=state
        # whether it writes rotation.zip: a website that sees the game folder sends the files from there
        self.archive=archive
        self.script=root/'scripts/ZitroStats-Core'
        require(self.script.is_dir() and state!=root and root not in state.parents,'Use a private exchange directory outside the game')
        for d in ('inbox','reviews','jobs','cache','thumbs','removed'):
            (state/d).mkdir(parents=True,exist_ok=True)
        self.files={}
        self.lookup={}
        # the inbox as due() read it: name -> ((time, size, inode), not_before, action); a restart reads it again
        self.inbox_seen={}
        self.folder_stamps=None
        # the random order as it was read last ('?': not yet)
        self.order_stamp='?'
        # why the answer to a job could not be written in the last pass over them (OSError)
        self.unsaved=None
        self.served=0
        self.share=Share(self)

    def stamps(self):
        stamps=[]
        for folder in FOLDERS:
            try: st=(self.root/folder).stat()
            except FileNotFoundError: stamps.append(None)
            else: stamps.append((st.st_ino,st.st_mtime_ns,st.st_ctime_ns))
        return stamps

    def scan(self):
        stamps=self.stamps()
        # the clock of the files stands still for up to 10 ms: a file that comes in the same tick as the change before it
        # leaves the stamp of the folder as it is. A folder that changed just now counts as not looked at
        when=1 if os.name=='nt' else 2
        settled=all(s is None or s[when]<time.time_ns()-50_000_000 for s in stamps)
        self.files=files_at(self.root)
        self.lookup={name.casefold():name for name in self.files}
        # last: a look that failed is repeated
        self.folder_stamps=stamps if settled else None

    def comparison(self,ref,result):
        # a map with a conflicting file stays out, the other maps of the package go on. A map with a missing asset waits
        # for a moderator like the others: it goes in without the file only when the moderator saw the list and chose so
        # (confirm_missing of the approval)
        usable=[m for m in result['maps'] if not m['conflicts']]
        if not usable: return 'conflict'
        if not {f for m in usable for f in m['files']}.intersection(result['changes']):
            return 'installed' if len(usable)==len(result['maps']) else 'conflict'
        other=doc(self.state/'cache'/('pending-'+change_fingerprint(result)+'.json'))
        if other and other!=ref and (self.state/'inbox'/(other+'.zip')).is_file():
            record=doc(self.state/'reviews'/(other+'.json'),{})
            if record.get('status')=='pending' and not record.get('blocked_reason'):
                return 'pending'
        return None

    def save_review(self,path,review):
        fingerprint=review.get('fingerprint')
        save(path,review)
        if fingerprint:
            index=self.state/'cache'/('pending-'+fingerprint+'.json')
            if review['status']=='pending' and not review.get('blocked_reason'):
                save(index,review['id'])
            elif doc(index)==review['id']:
                index.unlink(missing_ok=True)

    def restore_reviews(self):
        # Older workers stored no comparison with the installed files. Keep
        # the moderation decision with its owner while preventing a no-op install.
        for archive in sorted((self.state/'inbox').glob('*.zip')):
            ref=archive.stem
            if not TOKEN.fullmatch(ref): continue
            record=self.state/'reviews'/(ref+'.json')
            review=doc(record,{})
            if review.get('status') in ('duplicate','invalid','approved','rejected'):
                archive.unlink(missing_ok=True)
                continue
            if review.get('status')!='pending': continue
            if review.get('schema')==3 or review.get('installing'):
                # Restore an index after an interrupted save to the exchange.
                if review.get('fingerprint') and not review.get('blocked_reason'):
                    save(self.state/'cache'/('pending-'+review['fingerprint']+'.json'),ref)
                continue
            # an older review gets the maps of 7.4.0 (their files, problems and unused scenery) and keeps its pictures
            try:
                require(not archive.is_symlink(),'Unsafe submission')
                checked=inspect_zip(archive,self.files)
                require(manifest(checked['files'])==manifest(review['files']),'Submitted contents changed')
                reason=self.comparison(ref,checked)
                thumbs={m.get('name'):m.get('thumb') for m in review.get('maps',[])}
                for m in checked['maps']:
                    if thumbs.get(m['name']): m['thumb']=thumbs[m['name']]
                review.pop('blocked_reason',None)
                review.pop('error',None)
                review.update(checked,fingerprint=change_fingerprint(checked))
                if reason: review.update(blocked_reason=reason,error=SUBMISSION_ERRORS[reason])
            except Exception as exc:
                review.update(blocked_reason='invalid',error=str(exc)[:240])
            review['schema']=3
            self.save_review(record,review)

    @staticmethod
    def undecidable(review):
        """'duplicate' or 'refused' for a package no moderator can approve (its maps are here, the same package came
        earlier, the check refused it), '' for any other."""
        status = review.get('status')
        if status == 'duplicate' or status == 'pending' and review.get('blocked_reason') in ('installed','pending'): return 'duplicate'
        return 'refused' if status == 'invalid' else ''

    def remove_duplicate(self, ref):
        record = self.state/'reviews'/(ref+'.json')
        receipt = self.state/'jobs'/(ref+'.json')
        review = doc(record)
        if review is None and doc(receipt, {}).get('outcome') == 'duplicate_removed':
            return
        require(review and review.get('id') == ref, 'Unknown submission')
        # the admin's "Remove duplicate" and "Remove from the list", or after a week: expire_reviews
        kind = self.undecidable(review)
        require(kind and not review.get('installing'), 'Only duplicate or refused submissions can be removed')

        # Thumbnails are content-addressed and shared with the public catalog and other reviews.
        unused = {m['thumb'] for m in review.get('maps', []) if re.fullmatch('[a-f0-9]{64}', m.get('thumb',''))}
        if unused:
            unused.difference_update(m.get('thumb') for m in doc(self.state/'catalog.json', {}).get('rows', []))
        for other in record.parent.glob('*.json'):
            if not unused: break
            if other != record:
                unused.difference_update(m.get('thumb') for m in doc(other)['maps'])
        for thumb in unused:
            (self.state/'thumbs'/(thumb+'.png')).unlink(missing_ok=True)

        fingerprint = review.get('fingerprint', '')
        if re.fullmatch('[a-f0-9]{64}', fingerprint):
            index = self.state/'cache'/('pending-'+fingerprint+'.json')
            if doc(index) == ref:
                index.unlink(missing_ok=True)
        (self.state/'inbox'/(ref+'.zip')).unlink(missing_ok=True)
        # Keep the existing submitter receipt valid. Remove the manifest last so an
        # interrupted cleanup can resume, including after the receipt has been written.
        save(receipt, dict(status='ok', action='inspect', outcome='duplicate_removed' if kind=='duplicate' else 'invalid_removed'))
        record.unlink()

    def expire_reviews(self, days=7):
        """A package nobody can decide about leaves the list of packages after a week, and its ZIP no longer counts
        against the room of the inbox (its sender heard why within two days: website lib/uploads.php). The buttons of
        the website take one at once."""
        limit = time.time() - days * 86400
        for record in (self.state/'reviews').glob('*.json'):
            if not TOKEN.fullmatch(record.stem): continue
            try:
                if record.stat().st_mtime > limit: continue
                review = doc(record, {})
                if self.undecidable(review) and not review.get('installing'): self.remove_duplicate(record.stem)
            except Exception as exc:
                print('An old package %s stays: %s' % (record.stem, str(exc)[:120]), file=sys.stderr, flush=True)

    def catalog(self):
        data_list=(self.root/'mapslist.txt').read_bytes()
        names,revision,_=decode_rotation(data_list)
        cachefile=self.state/'cache/maps.json'
        cache=doc(cachefile,{})
        rows=[]
        needed={}
        warnings=[]
        stamps={}
        def stamp_of(path):
            # the size and the time of a file, None for one that cannot be read: it is told with its map and left out,
            # one file does not keep the whole rotation from its page
            if path not in stamps:
                try:
                    with path.open('rb') as f: st=os.fstat(f.fileno())
                    stamps[path]=[st.st_size,st.st_mtime_ns]
                except OSError: stamps[path]=None
            return stamps[path]
        for name in names:
            self.serve()
            key=self.lookup.get(('maps/'+name+'.pms').casefold())
            row={'name':name,'assets':0,'bytes':0}
            if key:
                file=self.files[key]
                stamp=stamp_of(file)
                try:
                    require(stamp is not None,'Unreadable PMS')
                    needed['maps/'+name+'.pms']=file
                    entry=cache.get(key,{})
                    if entry.get('stamp')!=stamp or not (self.state/'thumbs'/(entry.get('thumb','')+'.png')).is_file():
                        require(stamp[0]<=8*1024*1024,'PMS exceeds size limit')
                        data=file.read_bytes()
                        thumb=digest(data)
                        image=io.BytesIO()
                        meta,deps=pms(data,preview=image)
                        atomic(self.state/'thumbs'/(thumb+'.png'),image.getvalue())
                        cache[key]=dict(stamp=stamp,meta=meta,deps=deps,thumb=thumb)
                    entry=cache[key]
                    aliases={}
                    assets,missing=dependency_files(entry['deps'],self.lookup,aliases)
                    missing += entry['meta'].get('invalid_references',[])
                    bad=[a for a in assets if stamp_of(self.files[a]) is None]
                    missing += bad
                    assets=[a for a in assets if a not in bad]
                    aliases={alias:path for alias,path in aliases.items() if path not in bad}
                    needed.update((alias,self.files[path]) for alias,path in aliases.items())
                    row.update(entry['meta'],thumb=entry['thumb'],members=['maps/'+name+'.pms',*sorted(aliases)],assets=len(assets),bytes=stamp[0],
                               asset_bytes=sum(stamps[self.files[a]][0] for a in assets),missing=missing)
                    warnings.extend(name+': '+m for m in missing)
                except ValueError as exc:
                    row['error']=str(exc)
                    warnings.append(name+': '+row['error'])
            else:
                row['error']='Missing PMS'
                warnings.append(name+': Missing PMS')
            rows.append(row)
        save(cachefile,cache)
        signature=digest(json.dumps([2,revision,warnings,[(k,*stamps[p]) for k,p in sorted(needed.items())]]).encode())
        archive=self.state/'rotation.zip'
        if not self.archive:
            # of a worker that wrote one; a website on Windows may be sending it: then it goes with the next catalog
            for path in (archive,self.state/'cache/pack.json'):
                try: path.unlink(missing_ok=True)
                except OSError: pass
        elif not archive.exists() or doc(self.state/'cache/pack.json')!=signature:
            tmp=self.state/'cache/build.zip'
            tmp.unlink(missing_ok=True)
            # a disk nearly full is not filled up every few minutes by an archive that will not fit
            if archive.exists() and shutil.disk_usage(self.state).free<archive.stat().st_size:
                raise OSError(errno.ENOSPC,'Not enough room for a new archive')
            try:
                # (a file of before 1980 gets the first date a ZIP can hold)
                with zipfile.ZipFile(tmp,'w',zipfile.ZIP_DEFLATED,compresslevel=1,allowZip64=True,strict_timestamps=False) as z:
                    z.comment=signature.encode('ascii')
                    z.writestr('mapslist_rotation.txt',data_list)
                    for key,path in sorted(needed.items()):
                        self.serve()
                        z.write(path,key)
                    if warnings: z.writestr('missing-assets.txt','\n'.join(warnings))
                os.chmod(tmp,0o640)
                os.replace(tmp,archive)
                save(self.state/'cache/pack.json',signature)
            finally: tmp.unlink(missing_ok=True)
        inventory=sorted((p[5:-4] for p in self.files if p.startswith('maps/')),key=str.casefold)
        save(self.state/'catalog.json',dict(revision=revision,archive_id=signature,rows=rows,installed=inventory,
             zip_bytes=archive.stat().st_size if self.archive else 0,issues=len(warnings),updated=int(time.time())))

    def order(self):
        """The random order the game goes by ([MapVote] ShuffleMapList writes mapslist_random.txt) for the website, in
        order.json. The game says on its own whether it goes by it now (maplist_random_at of its record)."""
        path=self.root/'mapslist_random.txt'
        try: info=path.stat()
        except FileNotFoundError: stamp=None
        else: stamp=(info.st_mtime_ns,info.st_size)
        if stamp==self.order_stamp: return
        if stamp is None: (self.state/'order.json').unlink(missing_ok=True)
        else:
            names,revision,_=decode_rotation(path.read_bytes())
            save(self.state/'order.json',dict(revision=revision,names=names,at=int(info.st_mtime)))
        self.order_stamp=stamp

    def sync(self):
        path=self.state/'reload.json'
        request=doc(path)
        if not request or request['status']!='pending': return
        names,rev,encoding=rotation(self.root)
        marker=self.script/'rotation.request'
        ack=self.script/'rotation.ack'
        if rev==request['previous'] and rev!=request['revision']:
            data=('\r\n'.join(request['names'])+'\r\n').encode(encoding)
            require(digest(data)==request['revision'],'Rotation encoding changed')
            atomic(self.state/'cache/mapslist.previous.txt',(self.root/'mapslist.txt').read_bytes())
            atomic(self.root/'mapslist.txt',data)
        elif rev!=request['revision']:
            request['status']='conflict'
            save(path,request)
            return
        if ack.exists() and ack.read_text()==request['id']:
            marker.unlink(missing_ok=True)
            request['status']='loaded'
            save(path,request)
        elif not marker.exists() or marker.read_text()!=request['id']:
            atomic(marker,request['id'].encode())

    def change(self,job,names):
        pending=doc(self.state/'reload.json',{})
        if pending.get('id')==job['id']:
            self.sync()
            return
        # an add and a removal that waited out its undo window change one name of the list as it is now: an edit
        # made meanwhile does not undo them (and they change nothing else). While the game loads the preceding edit
        # (it looks every 5 seconds) they wait for it in the inbox; a whole list waits for nothing.
        single=job['action']=='add' or (job['action']=='remove' and 'not_before' in job)
        if single and pending.get('status')=='pending': raise Later('Wait for the game to acknowledge the preceding edit')
        require(pending.get('status')!='pending','Wait for the game to acknowledge the preceding edit')
        previous,rev,encoding=rotation(self.root)
        existing=set(previous)
        require(rev==job['revision'] or single,'Rotation changed. Refresh and retry.')
        require(0<len(names)<=20000,'Rotation must contain 1 to 20000 maps')
        for name in names:
            require(isinstance(name,str) and component(name) and (name in existing or ('maps/'+name+'.pms').casefold() in self.lookup),'Unknown map: '+str(name)[:120])
        data=('\r\n'.join(names)+'\r\n').encode(encoding)
        require(len(data)<=1048576,'Rotation exceeds 1 MiB')
        save(self.state/'reload.json',dict(id=job['id'],status='pending',previous=rev,revision=digest(data),names=names))
        self.sync()

    def apply(self,job):
        action=job['action']
        if action=='verifymail':
            return self.verifymail(job)
        if action=='newpass':
            return self.newpass(job)
        if action=='share':
            return self.share.job(job)
        if action=='deduplicate':
            ref=job.get('ref','')
            require(isinstance(ref,str) and TOKEN.fullmatch(ref),'Invalid submission')
            self.remove_duplicate(ref)
            return
        names,rev,_=rotation(self.root)
        inbox=self.state/'inbox'
        if action in ('replace','add','remove'):
            if action=='replace': names=job['names']
            else:
                name=job['name']
                if action=='add' and name.casefold() not in {n.casefold() for n in names}: names.append(name)
                if action=='remove': names=[n for n in names if n.casefold()!=name.casefold()]
            self.change(job,names)
            return
        ref=job['id'] if action=='inspect' else job.get('ref','')
        require(bool(TOKEN.fullmatch(ref)),'Invalid submission')
        archive=inbox/(ref+'.zip')
        record=self.state/'reviews'/(ref+'.json')
        if action=='approve':
            # Maps for the list wait until the game has loaded the edit before (not the one of this approval, stopped
            # halfway). Asked first: a waiting job comes back every pass, and checking the whole package takes long.
            wanted=job['maps'].values() if isinstance(job.get('maps'),dict) else ()
            pending=doc(self.state/'reload.json',{})
            if (job.get('append') or 'rotation' in wanted) and pending.get('status')=='pending' \
                    and pending.get('id') not in (job['id'],(doc(record) or {}).get('installing')):
                raise Later('Wait for the game to acknowledge the preceding edit')
            # they join the list as it is now; an edit by hand while their files go in is still noticed (change)
            job=dict(job,revision=rev)
        if self.folder_stamps!=self.stamps():
            self.scan()
        if action=='inspect':
            if record.exists(): return
            try:
                require(not archive.is_symlink(),'Unsafe submission')
                result=inspect_zip(archive,self.files)
                reason=self.comparison(ref,result)
                with zipfile.ZipFile(archive) as z:
                    for m in result['maps']:
                        name=next(k for k in result['files'] if k.casefold()==('maps/'+m['name']+'.pms').casefold())
                        preview=io.BytesIO()
                        # a file read from its own place in the ZIP (map_assets.package_path)
                        pms(read_entry(z,result['files'][name].get('zip',name)),True,preview)
                        m['thumb']=result['files'][name]['sha256']
                        atomic(self.state/'thumbs'/(m['thumb']+'.png'),preview.getvalue())
                status='duplicate' if reason in ('installed','pending') else ('invalid' if reason else 'pending')
                review=dict(id=ref,status=status,schema=3,fingerprint=change_fingerprint(result),**result)
                if reason: review.update(reason=reason,error=SUBMISSION_ERRORS[reason])
                self.save_review(record,review)
                if reason: archive.unlink(missing_ok=True)
            except Exception as exc:
                reason='export_warning' if isinstance(exc,ExportWarning) else 'invalid'
                # the names of the maps it holds (the list of packages names it by them)
                found=[n for n in getattr(exc,'maps',[]) if isinstance(n,str)][:16]
                self.refuse(ref,str(exc),reason,found)
                raise
            return
        if action=='install':
            return self.install_copy(job,ref,record)
        if action=='uninstall':
            return self.uninstall(job,ref,record,names,rev)
        review=doc(record)
        require(review and action in ('approve','reject'),'Unknown review')
        decision_id=job['id']
        if archive.is_symlink(): raise ValueError('Unsafe submitted file')
        if review.get('decision')==job['id'] and review['status'] in ('approved','rejected'):
            archive.unlink(missing_ok=True)
            return
        require(review['status']=='pending','Already reviewed')
        if action=='reject':
            # an installation that stopped halfway may be given up, but not while the game loads the list with its maps
            started=review.pop('installing',None)
            reload=doc(self.state/'reload.json',{})
            require(not started or reload.get('id')!=started or reload.get('status')!='pending','The game is loading the list with these maps')
            if started:
                # its files stay: other maps may use them. The website names them
                review['left']=[name for name in review.get('changes',[]) if (self.root/name).is_file()
                    and file_hash(self.root/name) in (review['files'][name]['sha256'],review['files'][name].get('clean_sha256'))]
            self.save_review(record,dict(review,status='rejected',decision=job['id']))
            archive.unlink(missing_ok=True)
            return
        require(not review.get('blocked_reason'),review.get('error','Submission cannot be installed'))
        current=inspect_zip(archive,self.files)
        require(manifest(current['files'])==manifest(review['files']),'Submitted contents changed')
        # a choice for each map (into the rotation, its files only, or left out); an older website
        # sends none: every map, into the rotation when it asks so
        decisions=job.get('maps')
        if isinstance(decisions,dict):
            require(len(decisions)<=16 and all(v in ('rotation','files','skip') for v in decisions.values()),'Invalid map decision')
        else:
            decisions={m['name']:('rotation' if job.get('append') else 'files') for m in current['maps']}
        chosen=[m for m in current['maps'] if decisions.get(m['name'],'skip')!='skip']
        require(chosen,'Choose at least one map to install')
        require(not any(m['conflicts'] for m in chosen),'Unresolved dependency or conflicting file')
        # a map goes in without its missing assets only when the moderator saw them and confirmed it
        require(not any(m['missing'] for m in chosen) or job.get('confirm_missing') is True,'Confirm installing maps with missing assets')
        append=any(decisions.get(m['name'])=='rotation' for m in chosen)
        # A retry after publishing files but before ACK must use the original
        # reload ticket if that edit is already in progress.
        if review.get('installing') and doc(self.state/'reload.json',{}).get('id')==review['installing']:
            job=dict(job,id=review['installing'])
            append=True
        files={f for m in chosen for f in m['files']}
        todo=[n for n in current['changes'] if n in files]
        if not todo and not review.get('installing') and not append:
            self.save_review(record,dict(review,blocked_reason='installed',error=SUBMISSION_ERRORS['installed']))
            raise ValueError(SUBMISSION_ERRORS['installed'])
        require(all(review.get('previous',{}).get(k)==v for k,v in current['previous'].items())
                and set(current['changes']).issubset(review.get('changes',current['changes']))
                and all(k in current['previous'] or k not in current['changes'] for k in review.get('previous',{})),
                'Installed files changed since review; submit again')
        require(not any(n in files for n in current['updates']) or job.get('confirm_updates') is True,
                'Confirm replacement of the listed map files')
        if not review.get('installing'):
            review['installing']=job['id']
            self.save_review(record,review)
        # Assets first. Atomic no-clobber links allow a failed installation to resume.
        with zipfile.ZipFile(archive) as z:
            for name in sorted(todo,key=lambda n:n.startswith('maps/')):
                dest=self.root/name
                require(dest.parent.resolve()==dest.parent and not dest.is_symlink(),'Unsafe installation directory')
                dest.parent.mkdir(parents=True,exist_ok=True)
                previous=current['previous'].get(name)
                item=current['files'][name]
                # a map goes in without the scenery entries none of its props shows (map_assets.clean_pms)
                expected=item.get('clean_sha256',item['sha256'])
                if dest.exists() and not previous:
                    require(file_hash(dest) in (expected,item['sha256']),'Destination changed')
                    continue
                # a file another shared server has with the same path and contents is linked, not copied
                tmp=self.share.twin_temp(name,expected,dest.parent)
                fd=None
                # (its name lets Share.clean() take it away after a worker that was killed)
                if tmp is None: fd,tmp=tempfile.mkstemp(dir=dest.parent,prefix=PREFIX)
                try:
                    if fd is not None:
                        with os.fdopen(fd,'wb') as dst:
                            # read from the file's own place in the ZIP (map_assets.package_path)
                            member=item.get('zip',name)
                            if 'clean_sha256' in item:
                                dst.write(clean_pms(read_entry(z,member))[0])
                            else:
                                with z.open(member) as src: shutil.copyfileobj(src,dst)
                            dst.flush()
                            os.fsync(dst.fileno())
                    require(file_hash(Path(tmp))==expected,'File contents changed')
                    # a file linked from another shared server is that server's file too: its mode changes only when needed
                    if stat.S_IMODE(os.stat(tmp).st_mode)!=0o644: os.chmod(tmp,0o644)
                    if previous:
                        require(not dest.is_symlink() and dest.stat().st_size<=8*1024*1024,'Destination changed')
                        old=dest.read_bytes()
                        require(digest(old)==previous,'Destination changed')
                        backups=self.state/'cache'/'map-backups'
                        backups.mkdir(exist_ok=True)
                        backup=backups/(previous+'.pms')
                        if not backup.is_file() or file_hash(backup)!=previous: atomic(backup,old)
                        require(not dest.is_symlink() and file_hash(dest)==previous,'Destination changed')
                        os.replace(tmp,dest)
                    elif os.name == "nt":
                        os.rename(tmp, dest)  # Windows refuses to replace an existing destination.
                    else:
                        os.link(tmp, dest)
                finally: Path(tmp).unlink(missing_ok=True)
        self.scan()
        if append:
            present={name.casefold() for name in names}
            names += [m['name'] for m in chosen if decisions.get(m['name'])=='rotation' and m['name'].casefold() not in present]
            self.change(job,names)
        review.pop('installing',None)
        self.save_review(record,dict(review,status='approved',decision=decision_id,
                                     decisions={m['name']:decisions.get(m['name'],'skip') for m in current['maps']}))
        archive.unlink(missing_ok=True)

    def refuse(self,ref,error,reason='invalid',found=()):
        archive=self.state/'inbox'/(ref+'.zip')
        save(self.state/'reviews'/(ref+'.json'),dict(id=ref,status='invalid',reason=reason,error=error[:240],maps=[],found=list(found),files={},
             bytes=archive.stat().st_size if archive.is_file() else 0,conflicts=[]))
        archive.unlink(missing_ok=True)

    def install_copy(self,job,ref,record):
        """A package a moderator approved on another server of the website: this server checks it as a
        new submission, then installs the chosen maps that can go in here, without its rotation. Returns what went
        in and what stayed out (the website words it), with an English summary."""
        review=doc(record)
        if review is None:
            self.apply(dict(action='inspect',id=ref))
            review=doc(record)
            # the queue of this server shows where the package came from (a moderator here may decide it)
            if isinstance(job.get('origin'),int) and not isinstance(job.get('origin'),bool):
                review['origin']=job['origin']
                self.save_review(record,review)
        if review.get('decision')==job['id'] and review['status']=='approved':
            done=[k for k,v in review.get('decisions',{}).items() if v!='skip']
            return dict(message='Installed: '+', '.join(done),installed=done)
        if review['status']=='duplicate':
            require(review.get('reason')=='installed',review.get('error','Submission cannot be installed'))
            return dict(message=SUBMISSION_ERRORS['installed'],installed=[])
        require(review['status']=='pending' and not review.get('blocked_reason'),review.get('error','Submission cannot be installed'))
        wanted=job.get('maps')
        require(isinstance(wanted,dict) and len(wanted)<=16,'Invalid map decision')
        here={m['name']:m for m in review['maps']}
        decisions,left,kept=({},[],[])
        for name,choice in wanted.items():
            m=here.get(name)
            if choice=='skip' or m is None: continue
            # a map with a missing asset goes in when the moderator confirmed it for the package
            if m['conflicts'] or (m['missing'] and job.get('confirm_missing') is not True): left.append(name)
            # a map of the same name with other contents stays: a moderator of this server decides that one
            elif m.get('update') and job.get('confirm_updates') is not True: kept.append(name)
            else: decisions[name]='files'
        require(decisions,'None of the chosen maps can be installed here: '+', '.join(left+kept)[:200])
        self.apply(dict(job,action='approve',ref=ref,maps=decisions,append=False))
        note='Installed: '+', '.join(decisions)
        if left: note+='; left out (missing assets or conflicting files): '+', '.join(left)
        if kept: note+='; left out (would replace an installed map): '+', '.join(kept)
        return dict(message=note,installed=list(decisions),left=left,kept=kept)

    def uninstall(self,job,ref,record,names,rev):
        """The maps of an approved package leave this server, all of them or those job['maps'] names. They leave the
        rotation first; once the game has loaded the list without them their files go, with the images no map that stays
        names, and a map the package replaced comes back from its backup. What goes is packed into removed/<ref>.zip before,
        a package the upload form takes again. These stay: what the package did not bring, what changed since, a map of
        another approved package, and on the lead what another shared server still has (the lead would take it in again).
        The decision about each map becomes 'removed', 'back' or 'kept'; a package without a map left is 'removed'."""
        review=doc(record)
        require(review,'Unknown review')
        decisions,gone=review.get('decisions',{}),review.get('removed',{})
        if gone.get('job')==job['id']: return self.uninstalled(decisions,gone['maps'])
        require(review['status']=='approved','Only an approved package can be removed')
        wanted=job.get('maps',list(decisions))
        require(isinstance(wanted,list),'Invalid map decision')
        # the servers with shared files that got a copy go before the lead: their job has left their inbox
        for sid,copy in job.get('after',[]):
            require(isinstance(sid,int) and bool(TOKEN.fullmatch(copy)),'Invalid submission')
            if any((self.state.parent/str(sid)/'inbox'/(copy+end)).exists() for end in ('.json','.work')):
                raise Later('Wait for the other servers of this package')
        # an edit the game has not loaded yet: an earlier one, or the list without these maps
        if (doc(self.state/'reload.json',{}) or {}).get('status')=='pending':
            raise Later('Wait for the game to acknowledge the preceding edit')
        maps=[m for m in review['maps'] if decisions.get(m['name']) in INSTALLED and m['name'] in wanted and m.get('files')]
        require(maps,'This package has no maps to remove')
        brought,previous=set(review['changes']),review.get('previous',{})
        backups={name:self.state/'cache'/'map-backups'/(sha+'.pms') for name,sha in previous.items()}
        others=self.approved_maps(ref)
        mates=[game for _,game in self.share.games()] if self.share.data.get('role')=='lead' else []
        shared=lambda name: any((game/name).is_file() for game in mates)
        go,back,kept,leave=[],[],{},set()
        for m in maps:
            name=m['files'][0]
            now=self.own_hash(name)
            if now is None: leave.add(m['name'].casefold())
            elif name not in brought: kept[name]='before'
            elif now==previous.get(name): back.append(name)     # (put back by a removal that was stopped)
            elif now not in self.digests(review,name): kept[name]='changed'
            elif name in previous:
                if backups[name].is_file() and file_hash(backups[name])==previous[name]: back.append(name)
                else: kept[name]='backup'
            elif now in others.get(name,()): kept[name]='package'
            else:
                leave.add(m['name'].casefold())
                if shared(name): kept[name]='shared'
                else: go.append(name)
        left=[n for n in names if n.casefold() not in leave]
        if len(left)<len(names):
            self.change(dict(job,revision=rev),left)
            raise Later('Wait for the game to acknowledge the preceding edit')
        images=sorted({f for m in maps for f in m['files'][1:]}&brought)
        used=self.images_used(set(go),{name:backups[name] for name in back}) if images else ()
        for name in images:
            now=self.own_hash(name)
            if now is None: continue
            if now not in self.digests(review,name): kept[name]='changed'
            elif name in used: kept[name]='map'
            elif shared(name): kept[name]='shared'
            else: go.append(name)
        put=[name for name in back if self.own_hash(name)!=previous[name]]
        for name in go+put:
            require((self.root/name).parent.resolve()==(self.root/name).parent,'Unsafe installation directory')
        archive=self.state/'removed'/(ref+'.zip')
        if go or put: self.pack(archive,go+put)
        for name in put: atomic(self.root/name,backups[name].read_bytes(),0o644,PREFIX)
        for name in go: (self.root/name).unlink(missing_ok=True)
        self.scan()
        # with what earlier removals of this package took, also one that was stopped (its files are in the archive)
        went=set(gone.get('files',[]))
        if archive.is_file():
            with zipfile.ZipFile(archive) as z: went.update(z.namelist())
        here=lambda name: (self.root/name).is_file()
        for m in maps:
            name=m['files'][0]
            decisions[m['name']]='back' if name in back else 'kept' if name in kept else 'removed'
        gone=dict(job=job['id'],at=int(time.time()),maps=[m['name'] for m in maps],files=sorted(n for n in went if not here(n)),
                  kept={name:why for name,why in {**gone.get('kept',{}),**kept}.items() if here(name)})
        left=any(choice in INSTALLED for choice in decisions.values())
        self.save_review(record,dict(review,status='approved' if left else 'removed',decisions=decisions,removed=gone))
        return self.uninstalled(decisions,gone['maps'])

    @staticmethod
    def uninstalled(decisions,maps):
        """The answer to an uninstall: which of its maps went, came back in their earlier version and stayed."""
        went,back,kept=([name for name in maps if decisions[name]==what] for what in ('removed','back','kept'))
        return dict(message='Removed: '+', '.join(went),removed=went,back=back,kept=kept)

    @staticmethod
    def digests(review,name):
        """The digests of a file of a package: as it was sent, and as it goes in (map_assets.clean_pms)."""
        return {review['files'][name].get(key) for key in ('sha256','clean_sha256')}

    def own_hash(self,name):
        path=self.root/name
        return file_hash(path) if path.is_file() and not path.is_symlink() else None

    def approved_maps(self,ref):
        """The map files of the approved packages other than ref, with the digests they may have."""
        found={}
        for path in (self.state/'reviews').glob('*.json'):
            other=doc(path,{})
            if path.stem==ref or other.get('status')!='approved': continue
            for m in other['maps']:
                if other.get('decisions',{}).get(m['name']) in INSTALLED and m.get('files'):
                    found.setdefault(m['files'][0],set()).update(self.digests(other,m['files'][0]))
        return found

    def images_used(self,without,instead):
        """The images the maps of this game name: all but the files of without, the files of instead ({name: path}) read
        in place of theirs."""
        used=set()
        for name,path in self.files.items():
            if not name.startswith('maps/') or name in without: continue
            self.serve()
            try: used.update(dependency_files(image_names(instead.get(name,path)),self.lookup)[0])
            except (FileNotFoundError,ValueError): pass       # no map the game could load
            except OSError as exc: raise ValueError('No file was removed, this one cannot be read: '+name+' - '+short_reason(exc)) from exc
        return used

    def pack(self,archive,names):
        """Files of this game into an archive, with what it held before under other names."""
        tmp=archive.with_suffix('.tmp')
        try:
            with zipfile.ZipFile(tmp,'w',zipfile.ZIP_DEFLATED,compresslevel=1,strict_timestamps=False) as z:
                for name in names: z.write(self.root/name,name)
                if archive.is_file():
                    with zipfile.ZipFile(archive) as old:
                        for info in old.infolist():
                            if info.filename not in names: z.writestr(info,old.read(info))
            os.chmod(tmp,0o640)
            os.replace(tmp,archive)
        finally: tmp.unlink(missing_ok=True)

    def say(self,job):
        """A line of the website's chat: a file webchat-<ms>-<id>.txt beside the library (the name, then the
        text, UTF-8), which says it in the game as "[WWW] Name: text" and deletes the file. The text is up to
        WEBCHAT_LINES lines ("lines": the website wrapped a longer message at its words), each said on its own; a job
        of an older website has one "text"."""
        name,at=job.get('name'),job.get('at')
        lines=job.get('lines')
        if lines is None and isinstance(job.get('text'),str): lines=[job['text']]
        require(isinstance(name,str) and 0<len(name)<=24 and isinstance(lines,list) and 0<len(lines)<=WEBCHAT_LINES
            and all(isinstance(l,str) and l.strip()!='' and len(l)<=WEBCHAT_LINE for l in lines),'Invalid chat line')
        require(not any(ord(c)<32 or 0x7f<=ord(c)<0xa0 or c in '\u2028\u2029' for c in name+''.join(lines)),'Invalid chat line')
        text='\n'.join(lines)
        # a line dropped here leaves the reason in the worker's log (never its text): the website
        # says only that it handed the line over
        if not isinstance(at,int) or isinstance(at,bool) or time.time()-at>WEBCHAT_FRESH:
            print('Website chat: a line older than %d s was dropped'%WEBCHAT_FRESH,file=sys.stderr,flush=True)
            return
        # a game that reads no lines (stopped, or an older library) does not collect them without end
        if sum(1 for _ in self.script.glob('webchat-*.txt'))>=WEBCHAT_PENDING:
            print('Website chat: %d lines wait for the game, a new one was dropped'%WEBCHAT_PENDING,file=sys.stderr,flush=True)
            return
        atomic(self.script/('webchat-%013d-%s.txt'%(time.time_ns()//1000000,job['id'][:8])),(name+'\n'+text+'\n').encode('utf-8'))

    def ask_game(self,job,name,lines,known):
        """A question the game answers with one word: <name>-<job>.txt beside the library, which writes its answer to
        <name>-<job>.ans and deletes the question. The job waits in the inbox (Later) until the answer comes and leaves
        it as its result; a game that gives none within VERIFY_WAIT seconds (stopped, an older library) gets its
        question taken back, and the answer is 'timeout'. known(word): it is one of the answers."""
        at=job.get('at')
        require(isinstance(at,int) and not isinstance(at,bool),'Invalid request')
        ask=self.script/('%s-%s.txt'%(name,job['id']))
        answer=self.script/('%s-%s.ans'%(name,job['id']))
        # an answer that came after its question was taken back (the game was late) does not stay for ever
        for late in self.script.glob(name+'-*.ans'):
            try:
                if late!=answer and time.time()-late.stat().st_mtime>600: late.unlink()
            except OSError: pass
        if answer.exists():
            try: word=answer.read_bytes()[:64].decode('ascii','replace').strip()
            finally: answer.unlink(missing_ok=True)
            word=word if known(word) else 'busy'
            return dict(message=word,answer=word)
        if time.time()-at>VERIFY_WAIT:
            ask.unlink(missing_ok=True)
            return dict(message='timeout',answer='timeout')
        if not ask.exists(): atomic(ask,''.join('%s\n'%line for line in lines).encode('ascii'))
        raise Later('Wait for the game to answer')

    def verifymail(self,job):
        """The button of a verification e-mail (the website's p=mail&op=verify): the game checks the code as
        /verifyemail does and answers one word of VERIFY_ANSWERS."""
        account,code=job.get('account'),job.get('code')
        require(isinstance(account,int) and not isinstance(account,bool) and 0<account<2**31,'Invalid account')
        require(isinstance(code,str) and VERIFY_CODE.fullmatch(code) is not None,'Invalid code')
        return self.ask_game(job,'mailverify',(account,code),VERIFY_ANSWERS.__contains__)

    def newpass(self,job):
        """A new password from the website: the button of a reset e-mail (the code), or the account's page (old: the hash of
        the password of now). The website hashed the new one, so the password itself is in none of these files. The game
        checks and saves it as /resetpass does and answers one word of NEWPASS_ANSWERS, or the lengths it allows."""
        account,code,old=job.get('account'),job.get('code'),job.get('old')
        value,salt,rounds,size=job.get('hash'),job.get('salt'),job.get('iter'),job.get('len')
        require(all(isinstance(n,int) and not isinstance(n,bool) for n in (account,rounds,size)),'Invalid request')
        require(0<account<2**31 and 0<rounds<=2000000 and 0<size<=256,'Invalid request')
        def is_hex(text,length): return isinstance(text,str) and len(text)==length and HEX.fullmatch(text) is not None
        require(is_hex(value,64) and is_hex(salt,32),'Invalid request')
        if code is not None:
            require(isinstance(code,str) and VERIFY_CODE.fullmatch(code) is not None,'Invalid code')
            proof=('code',code)
        else:
            require(is_hex(old,64),'Invalid request')
            proof=('old',old)
        return self.ask_game(job,'newpass',(account,)+proof+(value,salt,rounds,size),
            lambda word: word in NEWPASS_ANSWERS or NEWPASS_LENGTH.fullmatch(word) is not None)

    def forget_answers(self,days=7):
        """Every check of an e-mail leaves an answer nobody asks for again; the history of the website reads the others.
        The files of a removed package go after REMOVED_DAYS."""
        for path in (self.state/'removed').glob('*.zip'):
            try:
                if path.stat().st_mtime<time.time()-REMOVED_DAYS*86400: path.unlink()
            except OSError: pass
        limit=time.time()-days*86400
        for path in (self.state/'jobs').glob('*.json'):
            try:
                if path.stat().st_mtime<limit and (doc(path,{}) or {}).get('action') in ('verifymail','newpass'): path.unlink()
            except (OSError,ValueError): pass

    def more_edits(self):
        """Another edit of the list waits, also a removal that can still be undone, or the game has not loaded the last
        one yet: the archive of the rotation would have to be packed again at once."""
        return (doc(self.state/'reload.json',{}) or {}).get('status')=='pending' or any(seen[2] in EDITS for seen in self.inbox_seen.values())

    def serve(self):
        """The urgent jobs, once a second in the middle of the long work on the catalog. They touch neither the list nor
        the files of the maps."""
        if time.monotonic()-self.served<1: return
        self.jobs(True)
        self.served=time.monotonic()

    def due(self,urgent_only=False):
        """The requests of the website to do now, oldest first: a job claimed before a crash (.work), then the
        new ones (.json). A removal waits out its undo window (not_before, a UNIX time); the website cancels it
        by renaming its file, and this worker claims a job by renaming it to .work - only one of the two wins."""
        found=[]
        seen={}
        for path in (self.state/'inbox').iterdir():
            if path.suffix not in ('.json','.work') or not TOKEN.fullmatch(path.stem): continue
            try: info=path.stat()
            except OSError: continue
            action=None
            if path.suffix=='.json' and info.st_size<=2097152 and not path.is_symlink():
                # the time and the kind of a job are read once for this version of its file (time, size, inode): a pass
                # reads only the new or changed files; a cancelled job (renamed) leaves the list. jobs() reads and checks
                # the file again when it claims it
                mark=(info.st_mtime_ns,info.st_size,getattr(info,'st_ino',0))
                hit=self.inbox_seen.get(path.name)
                if hit and hit[0]==mark: wait,action=hit[1],hit[2]
                else:
                    try: job=doc(path,{}) or {}
                    except (OSError,ValueError): job={}
                    wait,action=(job.get('not_before'),job.get('action')) if isinstance(job,dict) else (None,None)
                seen[path.name]=(mark,wait,action)
                if isinstance(wait,(int,float)) and not isinstance(wait,bool) and wait>time.time(): continue
            found.append((path.suffix!='.work',info.st_mtime_ns,path,action in URGENT))
        self.inbox_seen=seen
        if urgent_only: return [f[2] for f in sorted(found) if f[3]][:32]
        # the oldest 32 in their turn (the edits of the list keep their order); the chat lines and the answers to
        # e-mail checks, which go stale within a minute, get their own share behind edits that wait for the game
        found.sort()
        picked=found[:32]+[f for f in found[32:] if f[3]][:32]
        return [f[2] for f in picked]

    def jobs(self,urgent_only=False):
        """Does the waiting jobs of the website; True when the catalog has to be made again. An answer that cannot be
        written (a full disk) leaves its reason in self.unsaved and its job claimed: a later pass does it again."""
        changed=False
        self.unsaved=None
        for path in self.due(urgent_only):
            # A job found as .work: the worker was stopped in the middle of it. It is done once more; the second time it
            # is given up, as a job that kills the worker would come back at every start and hold up everything else.
            again=self.state/'cache'/('again-'+path.stem)
            try: changed|=self.do(path,again)
            except OSError as exc:
                self.unsaved=self.unsaved or exc
                # it did not stop the worker: this try does not count
                try: again.unlink(missing_ok=True)
                except OSError: pass
        return changed

    def do(self,path,again):
        """One job of the inbox; True when it changed the list or the maps."""
        changed=False
        work=path.with_suffix('.work')
        stopped=path==work and again.exists()
        if path!=work:
            try: path.rename(work)
            except OSError: return False
            self.inbox_seen.pop(path.name,None)
        elif not stopped: atomic(again,b'')
        result=self.state/'jobs'/(path.stem+'.json')
        answer=None
        try:
            require(work.stat().st_size<=2097152 and not work.is_symlink(),'Invalid job')
            job=doc(work)
            require(isinstance(job,dict) and job.get('id')==path.stem,'Invalid job ID')
            if job.get('action')=='say':
                # a chat line leaves no result: the website does not wait for one
                try: self.say(job)
                except Exception as exc: print('Website chat: a line was dropped: %s'%str(exc)[:120],file=sys.stderr,flush=True)
            elif not result.exists():
                if stopped:
                    # a package without a review goes; an approval keeps its own, a moderator can resume it
                    if job.get('action') in ('inspect','install') and not (self.state/'reviews'/(path.stem+'.json')).exists():
                        self.refuse(path.stem,'The check was stopped twice')
                    raise ValueError('The worker was stopped twice while doing this')
                note=self.apply(job)
                changed=job['action'] in EDITS
                extra={}
                if isinstance(note,dict):
                    extra={k:([str(n)[:120] for n in v][:16] if isinstance(v,list) else str(v)[:240]) for k,v in note.items()}
                answer=dict(status='ok',action=job['action'],**extra)
        except Later as exc:
            # back to the inbox for the next pass, in its turn (a rename keeps the time of the job), for a while
            try:
                if time.time()-work.stat().st_mtime<GAME_WAIT:
                    work.rename(work.with_suffix('.json'))
                    again.unlink(missing_ok=True)
                    return changed
            except OSError: pass
            answer=dict(status='error',message=str(exc)[:240])
        except Exception as exc:
            answer=dict(status='error',message=str(exc)[:240])
        if answer: save(result,answer)
        work.unlink(missing_ok=True)
        again.unlink(missing_ok=True)
        return changed


class Retry:
    """A step of the worker's loop that failed (a full disk, a file nobody may read) is told once, until the reason is
    another one, and tried again after 10 seconds, then ever more rarely, every 5 minutes at last."""

    def __init__(self):
        self.told,self.pause,self.until=None,0,0

    def ready(self):
        return time.monotonic()>=self.until

    def failed(self,step,exc):
        # a temporary file has another name at every try
        name=Path(str(getattr(exc,'filename',None) or '')).name
        text='%s: %s%s'%(step,short_reason(exc),': '+name if name and not name.startswith(('tmp',PREFIX)) else '')
        if text!=self.told: print(text,file=sys.stderr,flush=True)
        self.told=text
        self.pause=min(self.pause*2 or 10,300)
        self.until=time.monotonic()+self.pause

    def done(self):
        self.__init__()


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--game',type=Path,required=True)
    parser.add_argument('--exchange',type=Path,required=True)
    parser.add_argument('--once',action='store_true')
    parser.add_argument('--no-archive',action='store_true',help='write no rotation.zip (hundreds of megabytes at every start of the game): '
                        'for a website that sees the maps/, textures/ and scenery-gfx/ folders of this game (asset_dirs, server_asset_dirs)')
    args=parser.parse_args()
    state=args.exchange.resolve()
    worker=Worker(args.game.resolve(),state,not args.no_archive)
    with (state/'cache/worker.lock').open('a+b') as lock:
        if os.name=='nt':
            import msvcrt
            lock.seek(0)
            msvcrt.locking(lock.fileno(),msvcrt.LK_NBLCK,1)
        else:
            import fcntl
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        # who this worker is, for the other workers and the website (only the worker that holds the lock says it;
        # a full disk delays it to a later pass, the rotation goes on)
        identity=False
        deadline=0
        indexed_stamp=None
        tidied=0        # when the old answers were looked at (0: this worker has not started its work yet)
        behind=None     # since when the catalog is older than the list or the maps
        changed=False
        steps={}

        if not args.once:
            threading.stack_size(262144)
            try: Commands(worker.root,state).start()
            except OSError as exc: print('No commands of the website: %s'%exc,file=sys.stderr,flush=True)

        def step(name,work):
            """Does a step of the loop. An error of the disk or of a file ends neither the worker nor the chat of the
            website: the step waits and is done again (Retry)."""
            retry=steps.setdefault(name,Retry())
            if not retry.ready(): return False
            try: work()
            except (OSError,ValueError) as exc:
                if args.once: raise
                retry.failed(name,exc)
                return False
            retry.done()
            return True

        def look():
            nonlocal tidied
            worker.scan()
            if not tidied:
                worker.share.clean()
                worker.restore_reviews()
            worker.expire_reviews()
            if not tidied or time.monotonic()-tidied>=86400:
                worker.forget_answers()
                tidied=time.monotonic()

        def jobs():
            nonlocal changed
            changed=worker.jobs()
            if worker.unsaved: raise worker.unsaved

        def build():
            # a file may have come or gone since the last look
            if worker.folder_stamps!=worker.stamps(): worker.scan()
            worker.catalog()

        while True:
            if not identity:
                try:
                    write_identity(worker)
                    identity=True
                except OSError as exc:
                    print('worker.json not written yet: %s'%exc,file=sys.stderr,flush=True)
            step('The list of maps',worker.sync)
            step('The random order of the maps',worker.order)
            refresh=False
            if time.monotonic()>=deadline:
                # while this server links its map files the catalog is not refreshed (each linked file changes its time):
                # it is rebuilt once, when the linking ends
                linking=indexed_stamp is not None and worker.share.linking()
                if not linking: refresh=step('The files of the maps',look)
                if linking or refresh: deadline=time.monotonic()+300
            changed=False
            # after an answer that could not be written only the chat and the checks of e-mails go on for a while
            if not step('The answers to the website',jobs): step('The chat of the website',lambda: worker.jobs(True))
            # a problem of the shared map files never stops the rotation (Share.step ends its task on errors itself)
            try: worker.share.step()
            except Exception as exc: print('Shared map files: %s'%exc,file=sys.stderr,flush=True)
            refresh=worker.share.take_rebuild() or refresh
            try:
                info=(worker.root/'mapslist.txt').stat()
                stamp=(info.st_mtime_ns,info.st_size,info.st_ino)
            except OSError: stamp=()
            if behind is None and (changed or refresh or stamp!=indexed_stamp): behind=time.monotonic()
            # the archive holds hundreds of megabytes: a row of edits gives one or two of them, not one each
            if behind is not None and (args.once or args.no_archive or indexed_stamp is None or time.monotonic()-behind>=BUILD_WAIT or not worker.more_edits()) \
                    and step('The catalog of the rotation' if args.no_archive else 'The archive of the rotation',build):
                indexed_stamp=stamp
                behind=None
                deadline=time.monotonic()+300
            if args.once: break
            time.sleep(2)

if __name__=='__main__':
    main()
