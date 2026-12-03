"""Read Soldat 1.7 PMS metadata and validate map submissions outside the HTTP process."""
import hashlib
import io
import math
from pathlib import Path, PurePosixPath
import re
import stat
import struct
import zipfile

MIB = 1024 * 1024
FOLDERS = ('maps', 'textures', 'textures/edges', 'scenery-gfx')
FORMATS = {'.png': 'PNG', '.bmp': 'BMP', '.jpg': 'JPEG', '.jpeg': 'JPEG', '.gif': 'GIF', '.tga': 'TGA'}
RESERVED = re.compile(r'^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)', re.I)


class ExportWarning(ValueError):
    """An incomplete rotation download was submitted for installation."""


def require(ok, message):
    if not ok:
        raise ValueError(message)


def component(name):
    return (0 < len(name) <= 120 and name.strip(' .') == name and '..' not in name
            and not RESERVED.match(name) and not re.search(r'[\x00-\x1f\x7f/\\:"<>|?*]', name))


def pms(data, strict=False, preview=None):
    pos = 0

    def take(n):
        nonlocal pos
        start = pos
        pos += n
        require(n >= 0 and pos <= len(data), 'Incomplete PMS')
        return start

    def number(limit):
        result = struct.unpack_from('<i', data, take(4))[0]
        require(0 <= result <= limit, 'PMS section exceeds its limit')
        return result

    def string(at, size):
        n = data[at]
        require(n <= size or not strict, 'Invalid PMS string')
        return data[at+1:at+1+min(n,size)].split(b'\0')[0].decode('cp1252', errors='replace')

    require(92 <= len(data) <= 8*MIB, 'Invalid PMS length')
    take(88)
    require(not strict or struct.unpack_from('<i', data)[0] == 11, 'Expected a version 11 PMS')
    texture = string(43, 24)
    polys = number(5000 if strict else 20000)
    require(polys > 0, 'Empty geometry')
    xs, ys, triangles = [], [], []
    for _ in range(polys):
        at = take(121)
        for j in (0,28,56):
            x,y = struct.unpack_from('<ff', data, at+j)
            require(math.isfinite(x) and math.isfinite(y) and max(abs(x),abs(y)) < 2000000,'Invalid vertex')
            xs.append(x)
            ys.append(y)
            if strict:
                floats = struct.unpack_from('<4f4x2f', data, at+j)
                require(all(math.isfinite(v) and abs(v)<2000000 for v in floats),'Invalid vertex attributes')
        if preview is not None:
            b,g,r=data[at+16:at+19]
            triangles.append((tuple(zip(xs[-3:],ys[-3:])),(r,g,b)))
        if strict:
            require(data[at+120]<=25 and all(math.isfinite(v) and abs(v)<2000000 for v in struct.unpack_from('<9f',data,at+84)), 'Invalid polygon')
    div = number(2000000)
    require(div > 0, 'Invalid sector size')
    grid = number(25 if strict else 200)
    for _ in range((grid*2+1)**2):
        n = struct.unpack_from('<H',data,take(2))[0]
        at = take(2*n)
        if strict and n:
            refs=struct.unpack_from('<%dH'%n,data,at)
            require(n<=polys and min(refs)>=1 and max(refs)<=polys,'Invalid sector reference')
    props = number(500 if strict else 5000)
    styles=set()
    for _ in range(props):
        at=take(44)
        if strict and data[at]:
            require(data[at+40]<=2 and all(abs(v)<2000000 for v in struct.unpack_from('<ii',data,at+4)),'Invalid scenery dimensions or layer')
        if data[at] and data[at+40]<=2:
            styles.add(struct.unpack_from('<H',data,at+2)[0])
            if strict:
                require(all(math.isfinite(v) and abs(v)<2000000 for v in struct.unpack_from('<5f',data,at+12)),'Invalid scenery position')
    scenery=number(500 if strict else 5000)
    require(not strict or all(1<=n<=scenery for n in styles),'Invalid scenery reference')
    names=[string(take(55),50) for _ in range(scenery)]
    deps=[('textures',texture)]+[('scenery-gfx',n) for i,n in enumerate(names,1) if i in styles]
    bad_refs=[folder+'/'+name for folder,name in deps if not component(name) or Path(name).suffix.lower() not in FORMATS]
    require(not strict or not bad_refs,'Invalid image reference in PMS')
    deps=[(folder,name) for folder,name in deps if folder+'/'+name not in bad_refs]
    counts={}
    for key,limit,size in [('colliders',128,16),('spawns',255,16),('waypoints',5000,112)]:
        if not strict and pos==len(data):
            counts[key]=0
            continue
        n=number(limit if strict else 20000)
        counts[key]=n
        at=take(n*size)
        if strict and key=='waypoints':
            for j in range(n):
                base=at+j*size
                c=struct.unpack_from('<i',data,base+28)[0]
                require(0<=c<=20 and all(0<=v<=n for v in struct.unpack_from('<%di'%c,data,base+32)), 'Invalid waypoint references')
        if strict and key=='spawns':
            for j in range(n):
                x,y,kind=struct.unpack_from('<iii',data,at+j*16+4)
                require(max(abs(x),abs(y))<2000000 and 0<=kind<=16,'Invalid spawn')
        if strict and key=='colliders':
            for j in range(n):
                require(all(math.isfinite(v) and abs(v)<2000000 for v in struct.unpack_from('<3f',data,at+j*16+4)), 'Invalid collider')
    require(not strict or (len(data)-pos<=4096 and not any(data[pos:])), 'Unexpected PMS trailer')
    if preview is not None:
        from PIL import Image, ImageDraw
        left,right,top,bottom=min(xs),max(xs),min(ys),max(ys)
        scale=min(150/max(1,right-left),110/max(1,bottom-top))
        ox,oy=80-(left+right)*scale/2,60-(top+bottom)*scale/2
        image=Image.new('RGB',(160,120),(data[70],data[69],data[68]))
        draw=ImageDraw.Draw(image)
        for points,color in triangles:
            draw.polygon([(x*scale+ox,y*scale+oy) for x,y in points],fill=color)
        image.save(preview,format='PNG')
    return dict(width=math.ceil(max(xs)-min(xs)),height=math.ceil(max(ys)-min(ys)),polygons=polys,
                props=props,texture=texture,invalid_references=bad_refs,**counts), sorted(set(deps))


def files_at(root):
    found={}
    for folder in FOLDERS:
        base=root/folder
        if not base.is_dir() or base.resolve()!=base: continue
        for file in sorted(base.iterdir()):
            if file.is_symlink() or not file.is_file() or not component(file.name): continue
            if (file.suffix.lower() == '.pms' if folder=='maps' else file.suffix.lower() in FORMATS):
                found[folder+'/'+file.name]=file
    return found


def file_hash(path):
    with path.open('rb') as src:
        digest = hashlib.sha256()
        for chunk in iter(lambda: src.read(65536), b''):
            digest.update(chunk)
    return digest.hexdigest()


def dependency_files(deps,lookup,aliases=None):
    selected, missing = {}, []
    for folder,name in deps:
        key=folder+'/'+name
        png=str(PurePosixPath(key).with_suffix('.png'))
        matches=[]
        for candidate in dict.fromkeys((key,png)):
            if path:=lookup.get(candidate.casefold()):
                matches.append(path)
                if aliases is not None: aliases[candidate]=path
        if not matches: missing.append(key)
        for path in matches: selected[path]=True
        if folder=='textures':
            for candidate in (name,str(PurePosixPath(name).with_suffix('.png')),str(PurePosixPath(name).with_suffix('.bmp'))):
                edge=lookup.get(('textures/edges/'+candidate).casefold())
                if edge:
                    selected[edge]=True
                    if aliases is not None: aliases['textures/edges/'+candidate]=edge
    return sorted(selected), sorted(set(missing))


def inspect_zip(path, installed):
    from PIL import Image
    require(0<path.stat().st_size<=64*MIB,'ZIP exceeds 64 MiB')
    entries, package, maps = {}, {}, {}
    expanded=0
    decoded_pixels=0
    # Bound central-directory allocations before ZipFile constructs every ZipInfo.
    with path.open('rb') as raw:
        raw.seek(max(0,path.stat().st_size-65557))
        tail=raw.read()
    end=tail.rfind(b'PK\x05\x06')
    require(end>=0 and len(tail)-end>=22,'Missing ZIP directory')
    disk,start_disk,local,total,central,offset,comment=struct.unpack_from('<4H2IH',tail,end+4)
    require(disk==start_disk==0 and 1<=local==total<=768 and central<=1048576
            and end+22+comment==len(tail) and tail[max(0,end-20):end-16]!=b'PK\x06\x07'
            and offset+central==path.stat().st_size-(len(tail)-end),'Invalid ZIP directory')
    with zipfile.ZipFile(path) as archive:
        infos=archive.infolist()
        require(1<=len(infos)<=768,'Maximum 768 entries')
        if any(entry.orig_filename=='missing-assets.txt' for entry in infos):
            raise ExportWarning('This ZIP contains a missing-assets report. Add its missing files, remove missing-assets.txt and resubmit.')
        for entry in infos:
            raw=entry.orig_filename
            require(raw==entry.filename and '\\' not in raw and not raw.startswith('/'),'Invalid ZIP path')
            parts=raw.rstrip('/').split('/')
            require(all(component(p) for p in parts),'Invalid ZIP name')
            mode=stat.S_IFMT(entry.external_attr>>16)
            require(mode in (0,stat.S_IFREG,stat.S_IFDIR) and not entry.flag_bits & 1,'Links and encrypted entries are unsupported')
            if entry.is_dir():
                require(raw.rstrip('/') in FOLDERS and entry.file_size==0,'Unexpected folder')
                continue
            require(mode!=stat.S_IFDIR and entry.compress_type in (zipfile.ZIP_STORED,zipfile.ZIP_DEFLATED),'Unsupported ZIP entry')
            folder='/'.join(parts[:-1])
            ext=PurePosixPath(raw).suffix.lower()
            require(folder in FOLDERS and (ext=='.pms' if folder=='maps' else ext in FORMATS),'Only maps and game images are accepted')
            require(raw.casefold() not in package and 0<entry.file_size<=16*MIB,'Duplicate or oversized entry')
            expanded+=entry.file_size
            require(expanded<=128*MIB,'Expanded package exceeds 128 MiB')
            with archive.open(entry) as src:
                data=src.read(entry.file_size+1)
            require(len(data)==entry.file_size,'Invalid decompressed length')
            if folder=='maps':
                require(len(maps)<16,'Maximum 16 maps per submission')
                meta,deps=pms(data,True)
                maps[raw]=(meta,deps)
            else:
                with Image.open(io.BytesIO(data)) as img:
                    require(img.format==FORMATS[ext] and img.width*img.height<=16_777_216 and max(img.size)<=8192
                            and getattr(img,'n_frames',1)<=64,'Invalid image format or dimensions')
                    img.verify()
                # Some formats validate the header before decoding their pixel data.
                with Image.open(io.BytesIO(data)) as img:
                    for frame in range(getattr(img,'n_frames',1)):
                        img.seek(frame)
                        decoded_pixels+=img.width*img.height
                        require(decoded_pixels<=128*1024*1024, 'Decoded images exceed the package limit')
                        img.load()
            package[raw.casefold()]=raw
            entries[raw]={'bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()}
    require(maps,'No maps/*.pms in this ZIP')
    lookup={name.casefold():name for name in installed}
    available=lookup|package
    used=set(maps)
    details=[]
    for name,(meta,deps) in maps.items():
        assets,missing=dependency_files(deps,available)
        used.update(assets)
        details.append(dict(name=name[5:-4],assets=assets,missing=missing,**meta))
    require(set(entries)==used.intersection(entries),'Unreferenced files in submitted ZIP')
    conflicts, changes, updates = [], [], {}
    for name,item in entries.items():
        old=lookup.get(name.casefold())
        if not old:
            changes.append(name)
            continue
        previous = installed[old]
        size = previous.stat().st_size
        # A reviewed update may replace its PMS. Images can be shared by other
        # maps and must keep their contents. Ignore casing on equivalent files.
        bounded = size <= (8 if name.startswith('maps/') else 16) * MIB
        sha = file_hash(previous) if bounded and (size == item['bytes'] or name.startswith('maps/')) else None
        if sha == item['sha256']:
            continue
        changes.append(name)
        if old == name and name.startswith('maps/') and sha:
            updates[name] = sha
        else:
            conflicts.append(name)
    return dict(maps=details,files=entries,bytes=expanded,zip_bytes=path.stat().st_size,
                changes=sorted(changes),updates=sorted(updates),previous=updates,conflicts=sorted(conflicts))
