"""Index one Soldat installation, build its download and process reviewed submissions."""
import argparse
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
import time
import zipfile
from map_assets import FOLDERS, ExportWarning, clean_pms, component, dependency_files, file_hash, files_at, inspect_zip, pms, read_entry, require
# 7.5.2: the shared map files of the servers of one machine (Later lives there: a job of the shared files waits too)
from map_share import Later, Share, write_identity

TOKEN = re.compile('[a-f0-9]{32}')
# how long an add or a due removal waits in the inbox for the game to load the preceding edit (seconds)
GAME_WAIT = 600
# a line of the website's chat older than this (seconds) is dropped: after a pause of the worker the game
# does not get a burst of old lines; at most WEBCHAT_PENDING lines wait for the game to say them
WEBCHAT_FRESH = 60
WEBCHAT_PENDING = 64
# 7.8.0: a message of the website's chat is at most this many lines in the game (the website wraps it at its words),
# each at most WEBCHAT_LINE characters
WEBCHAT_LINES = 3
WEBCHAT_LINE = 250
# 7.8.0: the button of a verification e-mail: the game's answers, and how long the game has to give one (seconds)
VERIFY_ANSWERS = ('verified', 'wrong', 'locked', 'expired', 'none', 'unknown', 'busy')
VERIFY_WAIT = 60
VERIFY_CODE = re.compile('[A-Za-z0-9]{4,64}')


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
        # the inbox as due() read it: name -> ((time, size, inode), not_before, urgent); a restart reads it again
        self.inbox_seen={}
        self.folder_stamps=None
        self.share=Share(self)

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
        # 7.4.0: a map with a conflicting file stays out, the other maps of the package go on. 7.17.2: a map with a
        # missing asset waits for a moderator like the others: it goes in without the file only when the moderator saw
        # the list and chose so (confirm_missing of the approval); 'missing' stays for the reviews of older workers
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

    def remove_duplicate(self, ref):
        record = self.state/'reviews'/(ref+'.json')
        receipt = self.state/'jobs'/(ref+'.json')
        review = doc(record)
        if review is None and doc(receipt, {}).get('outcome') == 'duplicate_removed':
            return
        require(review and review.get('id') == ref, 'Unknown submission')
        duplicate = review['status'] == 'duplicate' or (
            review['status'] == 'pending' and review.get('blocked_reason') in ('installed','pending'))
        # 7.17.1: a package the check refused goes the same way (the admin's "Remove from the list", or after a week:
        # expire_reviews)
        refused = review['status'] == 'invalid'
        require((duplicate or refused) and not review.get('installing'), 'Only duplicate or refused submissions can be removed')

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
        save(receipt, dict(status='ok', action='inspect', outcome='duplicate_removed' if duplicate else 'invalid_removed'))
        record.unlink()

    def expire_reviews(self, days=7):
        """7.17.1: a package the check refused leaves the list of packages after a week (its sender heard why within
        two days: website lib/uploads.php); the website's "Remove from the list" takes one at once"""
        limit = time.time() - days * 86400
        for record in (self.state/'reviews').glob('*.json'):
            if not TOKEN.fullmatch(record.stem): continue
            try:
                if record.stat().st_mtime > limit or doc(record, {}).get('status') != 'invalid': continue
                self.remove_duplicate(record.stem)
            except Exception as exc:
                print('An old refused package %s stays: %s' % (record.stem, str(exc)[:120]), file=sys.stderr, flush=True)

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
        if action=='verifymail':
            return self.verifymail(job)
        if action=='share':
            return self.share.job(job)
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
        require(not append or rotation(self.root)[1]==job.get('revision')
                or doc(self.state/'reload.json',{}).get('id')==job['id'],'Rotation changed. Refresh and retry.')
        pending=doc(self.state/'reload.json',{})
        require(not append or pending.get('status')!='pending' or pending.get('id')==job['id'],
                'Wait for confirmation of the preceding rotation')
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
                if tmp is None: fd,tmp=tempfile.mkstemp(dir=dest.parent)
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
        """A package a moderator approved on another server of the website (7.4.0): this server checks it as a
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
            # 7.17.2: a map with a missing asset goes in when the moderator confirmed it for the package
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

    def say(self,job):
        """A line of the website's chat (7.3.0): a file webchat-<ms>-<id>.txt beside the library (the name, then the
        text, UTF-8), which says it in the game as "[WWW] Name: text" and deletes the file. 7.8.0: the text is up to
        WEBCHAT_LINES lines ("lines": the website wrapped a longer message at its words), each said on its own; a job
        of an older website has one "text"."""
        name,at=job.get('name'),job.get('at')
        lines=job.get('lines')
        if lines is None and isinstance(job.get('text'),str): lines=[job['text']]
        require(isinstance(name,str) and 0<len(name)<=24 and isinstance(lines,list) and 0<len(lines)<=WEBCHAT_LINES
            and all(isinstance(l,str) and l.strip()!='' and len(l)<=WEBCHAT_LINE for l in lines),'Invalid chat line')
        require(not any(ord(c)<32 or 0x7f<=ord(c)<0xa0 or c in '\u2028\u2029' for c in name+''.join(lines)),'Invalid chat line')
        text='\n'.join(lines)
        # 7.7.0 (audit WWW-08): a line dropped here leaves the reason in the worker's log (never its text): the website
        # says only that it handed the line over
        if not isinstance(at,int) or isinstance(at,bool) or time.time()-at>WEBCHAT_FRESH:
            print('Website chat: a line older than %d s was dropped'%WEBCHAT_FRESH,file=sys.stderr,flush=True)
            return
        # a game that reads no lines (stopped, or an older library) does not collect them without end
        if sum(1 for _ in self.script.glob('webchat-*.txt'))>=WEBCHAT_PENDING:
            print('Website chat: %d lines wait for the game, a new one was dropped'%WEBCHAT_PENDING,file=sys.stderr,flush=True)
            return
        atomic(self.script/('webchat-%013d-%s.txt'%(time.time_ns()//1000000,job['id'][:8])),(name+'\n'+text+'\n').encode('utf-8'))

    def verifymail(self,job):
        """The button of a verification e-mail (7.8.0, the website's p=mail&op=verify): mailverify-<job>.txt beside the
        library (the account, the code), which checks the code as /verifyemail does and answers one word of
        VERIFY_ANSWERS in mailverify-<job>.ans. The job waits in the inbox (Later) until the answer comes and leaves
        it as its result; a game that gives none within VERIFY_WAIT seconds (stopped, an older library) gets its
        request taken back, and the answer is 'timeout'."""
        account,code,at=job.get('account'),job.get('code'),job.get('at')
        require(isinstance(account,int) and not isinstance(account,bool) and 0<account<2**31,'Invalid account')
        require(isinstance(code,str) and VERIFY_CODE.fullmatch(code) is not None,'Invalid code')
        require(isinstance(at,int) and not isinstance(at,bool),'Invalid request')
        ask=self.script/('mailverify-%s.txt'%job['id'])
        answer=self.script/('mailverify-%s.ans'%job['id'])
        # an answer that came after its request was taken back (the game was late) does not stay for ever
        for late in self.script.glob('mailverify-*.ans'):
            try:
                if late!=answer and time.time()-late.stat().st_mtime>600: late.unlink()
            except OSError: pass
        if answer.exists():
            try: word=answer.read_bytes()[:64].decode('ascii','replace').strip()
            finally: answer.unlink(missing_ok=True)
            return dict(message=word if word in VERIFY_ANSWERS else 'busy',answer=word if word in VERIFY_ANSWERS else 'busy')
        if time.time()-at>VERIFY_WAIT:
            ask.unlink(missing_ok=True)
            return dict(message='timeout',answer='timeout')
        if not ask.exists(): atomic(ask,('%d\n%s\n'%(account,code)).encode('ascii'))
        raise Later('Wait for the game to check the code')

    def due(self):
        """The requests of the website to do now, oldest first: a job claimed before a crash (.work), then the
        new ones (.json). A removal waits out its undo window (not_before, a UNIX time); the website cancels it
        by renaming its file, and this worker claims a job by renaming it to .work - only one of the two wins."""
        found=[]
        seen={}
        for path in (self.state/'inbox').iterdir():
            if path.suffix not in ('.json','.work') or not TOKEN.fullmatch(path.stem): continue
            try: info=path.stat()
            except OSError: continue
            urgent=False
            if path.suffix=='.json' and info.st_size<=2097152 and not path.is_symlink():
                # the time and the kind of a job are read once for this version of its file (time, size, inode): a pass
                # reads only the new or changed files; a cancelled job (renamed) leaves the list. jobs() reads and checks
                # the file again when it claims it
                mark=(info.st_mtime_ns,info.st_size,getattr(info,'st_ino',0))
                hit=self.inbox_seen.get(path.name)
                if hit and hit[0]==mark: wait,urgent=hit[1],hit[2]
                else:
                    try: job=doc(path,{}) or {}
                    except (OSError,ValueError): job={}
                    wait=job.get('not_before') if isinstance(job,dict) else None
                    urgent=isinstance(job,dict) and job.get('action') in ('say','verifymail')
                seen[path.name]=(mark,wait,urgent)
                if isinstance(wait,(int,float)) and not isinstance(wait,bool) and wait>time.time(): continue
            found.append((path.suffix!='.work',info.st_mtime_ns,path,urgent))
        self.inbox_seen=seen
        # the oldest 32 in their turn (the edits of the list keep their order); the chat lines and the answers to
        # e-mail checks, which go stale within a minute, get their own share behind edits that wait for the game
        found.sort()
        picked=found[:32]+[f for f in found[32:] if f[3]][:32]
        return [f[2] for f in picked]

    def jobs(self):
        changed=False
        for path in self.due():
            work=path.with_suffix('.work')
            # A job found as .work: the worker was stopped in the middle of it. It is done once more; the second time it
            # is given up, as a job that kills the worker would come back at every start and hold up everything else.
            again=self.state/'cache'/('again-'+path.stem)
            stopped=path==work and again.exists()
            if path!=work:
                try: path.rename(work)
                except OSError: continue
            elif not stopped: atomic(again,b'')
            result=self.state/'jobs'/(path.stem+'.json')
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
                    extra={}
                    if isinstance(note,dict):
                        extra={k:([str(n)[:120] for n in v][:16] if isinstance(v,list) else str(v)[:240]) for k,v in note.items()}
                    save(result,dict(status='ok',action=job['action'],**extra))
                    changed|=job['action'] in ('add','remove','replace','approve','install')
            except Later as exc:
                # back to the inbox for the next pass, in its turn (a rename keeps the time of the job), for a while
                try:
                    if time.time()-work.stat().st_mtime<GAME_WAIT:
                        work.rename(work.with_suffix('.json'))
                        again.unlink(missing_ok=True)
                        continue
                except OSError: pass
                save(result,dict(status='error',message=str(exc)[:240]))
            except Exception as exc:
                save(result,dict(status='error',message=str(exc)[:240]))
            work.unlink(missing_ok=True)
            again.unlink(missing_ok=True)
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
        # 7.5.2: who this worker is, for the other workers and the website (only the worker that holds the lock says it;
        # a full disk delays it to a later pass, the rotation goes on)
        identity=False
        deadline=0
        indexed_stamp=None
        while True:
            if not identity:
                try:
                    write_identity(worker)
                    identity=True
                except OSError as exc:
                    print('worker.json not written yet: %s'%exc,file=sys.stderr,flush=True)
            worker.sync()
            refresh=time.monotonic()>=deadline
            # 7.5.2: while this server links its map files the catalog is not refreshed every 5 minutes (each linked
            # file changes its time): it is rebuilt once, when the linking ends
            if refresh and indexed_stamp is not None and worker.share.linking():
                refresh=False
                deadline=time.monotonic()+300
            if refresh:
                worker.scan()
                if indexed_stamp is None: worker.restore_reviews()
                worker.expire_reviews()
            changed=worker.jobs()
            # a problem of the shared map files never stops the rotation (Share.step ends its task on errors itself)
            try: worker.share.step()
            except Exception as exc: print('Shared map files: %s'%exc,file=sys.stderr,flush=True)
            if worker.share.take_rebuild():
                worker.scan()
                refresh=True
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
