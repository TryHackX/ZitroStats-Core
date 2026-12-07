"""Index one Soldat installation, build its download and process reviewed submissions."""
import argparse
import io
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import tempfile
import time
import zipfile
from map_assets import FOLDERS, ExportWarning, component, dependency_files, file_hash, files_at, inspect_zip, pms, require

TOKEN = re.compile('[a-f0-9]{32}')
# how long an add or a due removal waits in the inbox for the game to load the preceding edit (seconds)
GAME_WAIT = 600


class Later(Exception):
    """The job stays in the inbox for a later pass: the game has not loaded the preceding edit yet."""


def digest(data):
    return hashlib.sha256(data).hexdigest()


def doc(path, default=None):
    return json.loads(path.read_text(encoding='utf8')) if path.exists() else default


def atomic(path, data):
    fd, name=tempfile.mkstemp(dir=path.parent)
    try:
        with os.fdopen(fd,'wb') as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.chmod(name,0o640)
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
    return [s.strip() for s in txt.splitlines() if s.strip()], digest(data), encoding


def rotation(root):
    return decode_rotation((root/'mapslist.txt').read_bytes())


def change_fingerprint(result):
    changes = sorted((name.casefold(), result['files'][name]['sha256']) for name in result['changes'])
    return digest(json.dumps(changes, ensure_ascii=False, separators=(',', ':')).encode())


SUBMISSION_ERRORS = {
    'installed': 'All submitted files are already installed.',
    'pending': 'The same changes are already awaiting review.',
    'conflict': 'A submitted file conflicts with an installed file.',
    'missing': 'Required map assets are missing.',
}


class Worker:
    def __init__(self,root,state):
        self.root=root
        self.state=state
        self.script=root/'scripts/ZitroStats-Core'
        require(self.script.is_dir() and state!=root and root not in state.parents,'Use a private exchange directory outside the game')
        for d in ('inbox','reviews','jobs','cache','thumbs'):
            (state/d).mkdir(parents=True,exist_ok=True)
        self.files={}
        self.lookup={}
        self.folder_stamps=None

    def stamps(self):
        stamps=[]
        for folder in FOLDERS:
            try: st=(self.root/folder).stat()
            except FileNotFoundError: stamps.append(None)
            else: stamps.append((st.st_ino,st.st_mtime_ns,st.st_ctime_ns))
        return stamps

    def scan(self):
        self.folder_stamps=self.stamps()
        self.files=files_at(self.root)
        self.lookup={name.casefold():name for name in self.files}

    def comparison(self,ref,result):
        if result['conflicts']: return 'conflict'
        if any(m['missing'] for m in result['maps']): return 'missing'
        if not result['changes']: return 'installed'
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
            if review.get('schema')==2:
                # Restore an index after an interrupted save to the exchange.
                if review.get('fingerprint') and not review.get('blocked_reason'):
                    save(self.state/'cache'/('pending-'+review['fingerprint']+'.json'),ref)
                continue
            try:
                require(not archive.is_symlink(),'Unsafe submission')
                checked=inspect_zip(archive,self.files)
                require(checked['files']==review['files'],'Submitted contents changed')
                reason=self.comparison(ref,checked)
                checked.pop('maps')  # retain its generated thumbnail references
                review.update(checked,fingerprint=change_fingerprint(checked))
                if reason: review.update(blocked_reason=reason,error=SUBMISSION_ERRORS[reason])
            except Exception as exc:
                review.update(blocked_reason='invalid',error=str(exc)[:240])
            review['schema']=2
            self.save_review(record,review)

    def remove_duplicate(self, ref):
        record = self.state/'reviews'/(ref+'.json')
        receipt = self.state/'jobs'/(ref+'.json')
        review = doc(record)
        if review is None and doc(receipt, {}).get('outcome') == 'duplicate_removed':
            return
        require(review and review.get('id') == ref, 'Unknown submission')
        duplicate = review['status'] == 'duplicate' or (
            review['status'] == 'pending' and review.get('blocked_reason') in ('installed','pending'))
        require(duplicate and not review.get('installing'), 'Only duplicate submissions can be removed')

        # Thumbnails are content-addressed and shared with the public catalog and other reviews.
        unused = {m['thumb'] for m in review['maps'] if re.fullmatch('[a-f0-9]{64}', m.get('thumb',''))}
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
        save(receipt, dict(status='ok', action='inspect', outcome='duplicate_removed'))
        record.unlink()

    def catalog(self):
        data_list=(self.root/'mapslist.txt').read_bytes()
        names,revision,_=decode_rotation(data_list)
        cachefile=self.state/'cache/maps.json'
        cache=doc(cachefile,{})
        rows=[]
        needed={}
        warnings=[]
        for name in names:
            key=self.lookup.get(('maps/'+name+'.pms').casefold())
            row={'name':name,'assets':0,'bytes':0}
            if key:
                file=self.files[key]
                st=file.stat()
                stamp=[st.st_size,st.st_mtime_ns]
                needed['maps/'+name+'.pms']=file
                try:
                    entry=cache.get(key,{})
                    if entry.get('stamp')!=stamp or not (self.state/'thumbs'/(entry.get('thumb','')+'.png')).is_file():
                        require(st.st_size<=8*1024*1024,'PMS exceeds size limit')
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
                    needed.update((alias,self.files[path]) for alias,path in aliases.items())
                    row.update(entry['meta'],thumb=entry['thumb'],members=['maps/'+name+'.pms',*sorted(aliases)],assets=len(assets),bytes=st.st_size,
                               asset_bytes=sum(self.files[a].stat().st_size for a in assets),missing=missing)
                    warnings.extend(name+': '+m for m in missing)
                except (ValueError,OSError) as exc:
                    row['error']=str(exc)
                    warnings.append(name+': '+row['error'])
            else:
                row['error']='Missing PMS'
                warnings.append(name+': Missing PMS')
            rows.append(row)
        save(cachefile,cache)
        signature=digest(json.dumps([2,revision,warnings,[(k,p.stat().st_size,p.stat().st_mtime_ns) for k,p in sorted(needed.items())]]).encode())
        archive=self.state/'rotation.zip'
        if not archive.exists() or doc(self.state/'cache/pack.json')!=signature:
            tmp=self.state/'cache/build.zip'
            try:
                with zipfile.ZipFile(tmp,'w',zipfile.ZIP_DEFLATED,compresslevel=1,allowZip64=True) as z:
                    z.comment=signature.encode('ascii')
                    z.writestr('mapslist_rotation.txt',data_list)
                    for key,path in sorted(needed.items()):
                        z.write(path,key)
                    if warnings: z.writestr('missing-assets.txt','\n'.join(warnings))
                os.chmod(tmp,0o640)
                os.replace(tmp,archive)
                save(self.state/'cache/pack.json',signature)
            finally: tmp.unlink(missing_ok=True)
        inventory=sorted((p[5:-4] for p in self.files if p.startswith('maps/')),key=str.casefold)
        save(self.state/'catalog.json',dict(revision=revision,archive_id=signature,rows=rows,installed=inventory,
             zip_bytes=archive.stat().st_size,issues=len(warnings),updated=int(time.time())))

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
        if action=='deduplicate':
            ref=job.get('ref','')
            require(isinstance(ref,str) and TOKEN.fullmatch(ref),'Invalid submission')
            self.remove_duplicate(ref)
            return
        names,_,_=rotation(self.root)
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
                        pms(z.read(name),True,preview)
                        m['thumb']=result['files'][name]['sha256']
                        atomic(self.state/'thumbs'/(m['thumb']+'.png'),preview.getvalue())
                status='duplicate' if reason in ('installed','pending') else ('invalid' if reason else 'pending')
                review=dict(id=ref,status=status,schema=2,fingerprint=change_fingerprint(result),**result)
                if reason: review.update(reason=reason,error=SUBMISSION_ERRORS[reason])
                self.save_review(record,review)
                if reason: archive.unlink(missing_ok=True)
            except Exception as exc:
                reason='export_warning' if isinstance(exc,ExportWarning) else 'invalid'
                save(record,dict(id=ref,status='invalid',reason=reason,error=str(exc)[:240],maps=[],files={},bytes=archive.stat().st_size if archive.is_file() else 0,conflicts=[]))
                archive.unlink(missing_ok=True)
                raise
            return
        review=doc(record)
        require(review and action in ('approve','reject'),'Unknown review')
        decision_id=job['id']
        if archive.is_symlink(): raise ValueError('Unsafe submitted file')
        if review.get('decision')==job['id'] and review['status'] in ('approved','rejected'):
            archive.unlink(missing_ok=True)
            return
        require(review['status']=='pending','Already reviewed')
        if action=='reject':
            require(not review.get('installing'),'Installation started; retry the approval to finish it')
            self.save_review(record,dict(review,status='rejected',decision=job['id']))
            archive.unlink(missing_ok=True)
            return
        require(not review.get('blocked_reason'),review.get('error','Submission cannot be installed'))
        # A retry after publishing files but before ACK must use the original
        # reload ticket if that edit is already in progress.
        if review.get('installing') and doc(self.state/'reload.json',{}).get('id')==review['installing']:
            job=dict(job,id=review['installing'],append=True)
        require(not job.get('append') or rotation(self.root)[1]==job['revision']
                or doc(self.state/'reload.json',{}).get('id')==job['id'],'Rotation changed. Refresh and retry.')
        pending=doc(self.state/'reload.json',{})
        require(not job.get('append') or pending.get('status')!='pending' or pending.get('id')==job['id'],
                'Wait for confirmation of the preceding rotation')
        current=inspect_zip(archive,self.files)
        require(current['files']==review['files'],'Submitted contents changed')
        require(not current['conflicts'] and not any(m['missing'] for m in current['maps']),
                'Unresolved dependency or conflicting file')
        if not current['changes'] and not review.get('installing'):
            self.save_review(record,dict(review,blocked_reason='installed',error=SUBMISSION_ERRORS['installed']))
            raise ValueError(SUBMISSION_ERRORS['installed'])
        require(all(review.get('previous',{}).get(k)==v for k,v in current['previous'].items())
                and set(current['changes']).issubset(review.get('changes',current['changes']))
                and all(k in current['previous'] or k not in current['changes'] for k in review.get('previous',{})),
                'Installed files changed since review; submit again')
        require(not current['updates'] or job.get('confirm_updates') is True,
                'Confirm replacement of the listed map files')
        if not review.get('installing'):
            review['installing']=job['id']
            self.save_review(record,review)
        # Assets first. Atomic no-clobber links allow a failed installation to resume.
        with zipfile.ZipFile(archive) as z:
            for name in sorted(current['changes'],key=lambda n:n.startswith('maps/')):
                dest=self.root/name
                require(dest.parent.resolve()==dest.parent and not dest.is_symlink(),'Unsafe installation directory')
                dest.parent.mkdir(parents=True,exist_ok=True)
                previous=current['previous'].get(name)
                if dest.exists() and not previous:
                    require(file_hash(dest)==current['files'][name]['sha256'],'Destination changed')
                    continue
                fd,tmp=tempfile.mkstemp(dir=dest.parent)
                try:
                    with os.fdopen(fd,'wb') as dst,z.open(name) as src:
                        shutil.copyfileobj(src,dst)
                        dst.flush()
                        os.fsync(dst.fileno())
                    require(file_hash(Path(tmp))==current['files'][name]['sha256'],'File contents changed')
                    os.chmod(tmp,0o644)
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
        if job.get('append'):
            present={name.casefold() for name in names}
            names += [m['name'] for m in current['maps'] if m['name'].casefold() not in present]
            self.change(job,names)
        review.pop('installing',None)
        self.save_review(record,dict(review,status='approved',decision=decision_id))
        archive.unlink(missing_ok=True)

    def due(self):
        """The requests of the website to do now, oldest first: a job claimed before a crash (.work), then the
        new ones (.json). A removal waits out its undo window (not_before, a UNIX time); the website cancels it
        by renaming its file, and this worker claims a job by renaming it to .work - only one of the two wins."""
        found=[]
        for path in (self.state/'inbox').iterdir():
            if path.suffix not in ('.json','.work') or not TOKEN.fullmatch(path.stem): continue
            try: info=path.stat()
            except OSError: continue
            if path.suffix=='.json' and info.st_size<=2097152 and not path.is_symlink():
                try: wait=(doc(path,{}) or {}).get('not_before')
                except (OSError,ValueError,AttributeError): wait=None
                if isinstance(wait,(int,float)) and not isinstance(wait,bool) and wait>time.time(): continue
            found.append((path.suffix!='.work',info.st_mtime_ns,path))
        return [path for _,_,path in sorted(found)[:32]]

    def jobs(self):
        changed=False
        for path in self.due():
            work=path.with_suffix('.work')
            if path!=work:
                try: path.rename(work)
                except OSError: continue
            result=self.state/'jobs'/(path.stem+'.json')
            try:
                require(work.stat().st_size<=2097152 and not work.is_symlink(),'Invalid job')
                job=doc(work)
                require(isinstance(job,dict) and job.get('id')==path.stem,'Invalid job ID')
                if not result.exists():
                    self.apply(job)
                    save(result,dict(status='ok',action=job['action']))
                    changed|=job['action'] in ('add','remove','replace','approve')
            except Later as exc:
                # back to the inbox for the next pass, in its turn (a rename keeps the time of the job), for a while
                try:
                    if time.time()-work.stat().st_mtime<GAME_WAIT:
                        work.rename(work.with_suffix('.json'))
                        continue
                except OSError: pass
                save(result,dict(status='error',message=str(exc)[:240]))
            except Exception as exc:
                save(result,dict(status='error',message=str(exc)[:240]))
            work.unlink(missing_ok=True)
        return changed


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--game',type=Path,required=True)
    parser.add_argument('--exchange',type=Path,required=True)
    parser.add_argument('--once',action='store_true')
    args=parser.parse_args()
    state=args.exchange.resolve()
    worker=Worker(args.game.resolve(),state)
    with (state/'cache/worker.lock').open('a+b') as lock:
        if os.name=='nt':
            import msvcrt
            lock.seek(0)
            msvcrt.locking(lock.fileno(),msvcrt.LK_NBLCK,1)
        else:
            import fcntl
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        deadline=0
        indexed_stamp=None
        while True:
            worker.sync()
            refresh=time.monotonic()>=deadline
            if refresh:
                worker.scan()
                if indexed_stamp is None: worker.restore_reviews()
            changed=worker.jobs()
            info=(worker.root/'mapslist.txt').stat()
            stamp=(info.st_mtime_ns,info.st_size,info.st_ino)
            if changed or refresh or stamp!=indexed_stamp:
                worker.catalog()
                indexed_stamp=stamp
                deadline=time.monotonic()+300
            if args.once: break
            time.sleep(2)

if __name__=='__main__':
    main()
