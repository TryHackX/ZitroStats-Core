"""Read Soldat 1.7 PMS metadata and validate map submissions outside the HTTP process."""
from contextlib import contextmanager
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
# the ways of packing a file of a package that are read: zipfile unpacks bzip2 and LZMA without a limit of memory
COMPRESSION = (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED)
FORMATS = {'.png': 'PNG', '.bmp': 'BMP', '.jpg': 'JPEG', '.jpeg': 'JPEG', '.gif': 'GIF', '.tga': 'TGA'}
RESERVED = re.compile(r'^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)', re.I)


class ExportWarning(ValueError):
    """An incomplete rotation download was submitted for installation."""


def require(ok, message):
    if not ok:
        raise ValueError(message)


def component(name):
    # with the characters nobody sees: a line end of Unicode would cut a name of the rotation in two, a mark of the
    # direction of the text shows it as another one
    return (0 < len(name) <= 120 and name.strip(' .') == name and '..' not in name
            and not RESERVED.match(name)
            and not re.search('[\x00-\x1f\x7f-\x9f/\\\\:"<>|?*\u200e\u200f\u2028-\u202e\u2066-\u2069]', name))


def package_path(raw):
    """Where a file of a package goes (its folder and name as installed), or None for a file that is no map
    and no game image (the lists and README of Map Packer, a missing/ report): a folder counts in any letter case and
    under folders of the pack's own (Soldat_MapPack/Maps/X.PMS goes to maps/X.pms), a PMS anywhere is a map, a map's
    extension becomes .pms; an image keeps its name and goes in only from textures/, textures/edges/ or scenery-gfx/.
    What macOS adds to a ZIP (the folder __MACOSX, the files ._name) holds attributes under the names of the files."""
    parts = [p for p in raw.replace('\\', '/').split('/') if p]
    if not parts or parts[-1].startswith('._') or '__macosx' in (p.lower() for p in parts):
        return None
    name = parts[-1]
    ext = PurePosixPath(name).suffix.lower()
    folders = [p.lower() for p in parts[:-1]]
    if ext == '.pms':
        return 'maps/' + name[:-4] + '.pms'
    if ext not in FORMATS:
        return None
    if folders[-2:] == ['textures', 'edges']:
        return 'textures/edges/' + name
    if folders and folders[-1] in ('textures', 'scenery-gfx'):
        return folders[-1] + '/' + name
    return None


def read_entry(archive, name):
    """The contents of a file of a package (its name or ZipInfo). Never archive.read: it unpacks whatever follows the
    size the header gives, gigabytes from a small file."""
    info = archive.getinfo(name) if isinstance(name, str) else name
    require(info.compress_type in COMPRESSION, 'Unsupported ZIP compression')
    require(0 < info.file_size <= 16*MIB, 'Empty or oversized file')
    with archive.open(info) as src:
        data = src.read(info.file_size+1)
    require(len(data) == info.file_size, 'Invalid decompressed length')
    return data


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
    # bytes after the waypoints, which the game never reads (some editors leave them), do not refuse a
    # map: clean_pms() cuts them; a run of up to 4096 zeros stays
    trailer = len(data)-pos if strict and (len(data)-pos > 4096 or any(data[pos:])) else 0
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
                props=props,texture=texture,invalid_references=bad_refs,trailer=trailer,**counts), sorted(set(deps))


def clean_pms(data):
    """The map without the scenery entries none of its props shows, as Soldat Map Tool cleans a map: an
    entry counts when an active prop of the layers 0 to 2 points at it; the kept entries keep their order and
    bytes, the props point at their new places (a prop whose entry went points at none), every other byte stays.
    Returns the bytes (the same object when nothing goes), the number of entries before and the removed names.
    Bytes after the waypoints go too (pms() 'trailer': the game never reads them), unless they are a run of
    up to 4096 zeros, which stays. Call it on a map pms() accepted."""
    pos = 88
    polys = struct.unpack_from('<i', data, pos)[0]
    pos += 4 + polys * 121 + 4
    grid = struct.unpack_from('<i', data, pos)[0]
    pos += 4
    for _ in range((grid * 2 + 1) ** 2):
        pos += 2 + 2 * struct.unpack_from('<H', data, pos)[0]
    props = struct.unpack_from('<i', data, pos)[0]
    first = pos + 4
    table = first + props * 44
    count = struct.unpack_from('<i', data, table)[0]
    entries = [data[table + 4 + i * 55:table + 4 + (i + 1) * 55] for i in range(count)]
    rest = table + 4 + count * 55
    require(rest <= len(data), 'Incomplete PMS')
    # where the waypoints end (colliders and spawns of 16 bytes, waypoints of 112), as pms() reads them
    end = rest
    for size in (16, 16, 112):
        if end + 4 > len(data):
            end = len(data)
            break
        end += 4 + size * max(0, struct.unpack_from('<i', data, end)[0])
    end = min(end, len(data))
    stop = end if len(data) - end > 4096 or any(data[end:]) else len(data)
    used = set()
    for i in range(props):
        at = first + i * 44
        style = struct.unpack_from('<H', data, at + 2)[0]
        if data[at] and data[at + 40] <= 2 and 1 <= style <= count:
            used.add(style)
    if len(used) == count:
        return (data[:stop] if stop < len(data) else data), count, []
    place = {old: new for new, old in enumerate(sorted(used), 1)}
    out = bytearray(data[:first])
    for i in range(props):
        prop = bytearray(data[first + i * 44:first + (i + 1) * 44])
        struct.pack_into('<H', prop, 2, place.get(struct.unpack_from('<H', prop, 2)[0], 0))
        out += prop
    out += struct.pack('<i', len(used))
    for old in sorted(used):
        out += entries[old - 1]
    out += data[rest:stop]
    removed = [e[1:1 + min(e[0], 50)].split(b'\0')[0].decode('cp1252', errors='replace')
               for i, e in enumerate(entries, 1) if i not in used]
    return bytes(out), count, removed


def image_names(file):
    """The images a map file names, as pms() returns them, but of every scenery entry, also one no prop shows: what the
    map may need. It reads past the polygons and checks nothing else, for thousands of maps in a row (Worker.uninstall)."""
    def number(at, limit):
        n = struct.unpack_from('<i', data, at)[0]
        require(0 <= n <= limit, 'PMS section exceeds its limit')
        return n

    try:
        with file.open('rb') as f:
            head = data = f.read(92)
            f.seek(92 + 121*number(88, 20000))
            data = f.read(8*MIB)
        pos = 8
        for _ in range((number(4, 200)*2+1)**2):
            pos += 2 + 2*(data[pos] | data[pos+1] << 8)
        pos += 4 + 44*number(pos, 5000)
        texts = [(data, pos+4+55*i, 50) for i in range(number(pos, 5000))]
        names = [raw[at+1:at+1+min(raw[at],size)].split(b'\0')[0].decode('cp1252', errors='replace')
                 for raw, at, size in [(head, 43, 24)]+texts]
    except (struct.error, IndexError):
        raise ValueError('Incomplete PMS') from None
    return [('scenery-gfx' if i else 'textures', name) for i, name in enumerate(names)
            if component(name) and Path(name).suffix.lower() in FORMATS]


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


@contextmanager
def decoding():
    """Pillow words what it cannot read with places in memory and names of its own parts: one plain reason instead."""
    try:
        yield
    except Exception:
        raise ValueError('Unreadable image') from None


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
    skipped=[]
    with zipfile.ZipFile(path) as archive:
        infos=archive.infolist()
        require(1<=len(infos)<=768,'Maximum 768 entries')
        if any(entry.orig_filename=='missing-assets.txt' for entry in infos):
            raise ExportWarning('This ZIP contains a missing-assets report. Add its missing files, remove missing-assets.txt and resubmit.')
        # where each entry goes (package_path: any letter case, under folders of the pack's own; None: a folder or
        # a file that is no map and no game image, left out and listed instead of refusing the package), and the maps
        # the package holds, which the list of packages shows even when the check refuses it (ValueError.maps)
        places=[]
        for entry in infos:
            kind=stat.S_IFMT(entry.external_attr>>16)
            places.append(None if entry.is_dir() or kind==stat.S_IFDIR else package_path(entry.orig_filename))
        found=sorted({p[5:-4][:120] for p in places if p and p.startswith('maps/')},key=str.casefold)[:16]
        for entry,dest in zip(infos,places):
            raw=entry.orig_filename
            if dest is None:
                if not entry.is_dir() and stat.S_IFMT(entry.external_attr>>16)!=stat.S_IFDIR: skipped.append(raw[:160])
                continue
            mode=stat.S_IFMT(entry.external_attr>>16)
            folder,_,name=dest.rpartition('/')
            try:
                require(raw==entry.filename and len(raw)<=400,'Invalid ZIP path')
                require(component(name),'Invalid file name')
                require(mode in (0,stat.S_IFREG) and not entry.flag_bits & 1,'Links and encrypted entries are unsupported')
                require(dest.casefold() not in package,'Another file of the package goes to '+dest)
                data=read_entry(archive,entry)
                expanded+=len(data)
                require(expanded<=128*MIB,'Expanded package exceeds 128 MiB')
                clean=None
                if folder=='maps':
                    require(len(maps)<16,'Maximum 16 maps per submission')
                    meta,deps=pms(data,True)
                    # the map as it is installed: without the scenery entries none of its props shows and
                    # without the bytes after its waypoints
                    clean,total,removed=clean_pms(data)
                    if clean is not data:
                        require(pms(clean,True)[1]==deps,'Scenery cleanup changed the map assets')
                    meta.update(scenery=total,scenery_removed=removed)
                    maps[dest]=(meta,deps)
                else:
                    ext=PurePosixPath(name).suffix.lower()
                    with decoding(): img=Image.open(io.BytesIO(data))
                    with img:
                        with decoding(): frames=getattr(img,'n_frames',1)
                        require(img.format==FORMATS[ext] and img.width*img.height<=16_777_216 and max(img.size)<=8192
                                and frames<=64,'Invalid image format or dimensions')
                        with decoding(): img.verify()
                    # Some formats validate the header before decoding their pixel data.
                    with decoding(): img=Image.open(io.BytesIO(data))
                    with img:
                        for frame in range(frames):
                            with decoding(): img.seek(frame)
                            decoded_pixels+=img.width*img.height
                            require(decoded_pixels<=128*1024*1024, 'Decoded images exceed the package limit')
                            with decoding(): img.load()
            except Exception as exc:
                # the reason names the file it comes from (the website words the reasons it knows)
                error=ValueError(raw[:160]+': '+(str(exc) or type(exc).__name__)[:200])
                error.maps=found
                raise error from None
            package[dest.casefold()]=dest
            entries[dest]={'bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()}
            # the file's own place in the ZIP when it goes elsewhere (the installation and the preview read it)
            if dest!=raw: entries[dest]['zip']=raw
            if clean is not None and clean is not data:
                entries[dest].update(clean_bytes=len(clean),clean_sha256=hashlib.sha256(clean).hexdigest())
    if not maps:
        error=ValueError('No maps/*.pms in this ZIP')
        error.maps=found
        raise error
    lookup={name.casefold():name for name in installed}
    available=lookup|package
    used=set(maps)
    details=[]
    for name,(meta,deps) in maps.items():
        assets,missing=dependency_files(deps,available)
        used.update(assets)
        # the files of the package the map needs: what installing it alone copies
        details.append(dict(name=name[5:-4],assets=assets,missing=missing,files=[name]+[a for a in assets if a in entries],**meta))
    # a file no map of the package uses is not installed (listed, not a reason to refuse the package)
    unused=sorted(set(entries)-used)
    conflicts, changes, updates = [], [], {}
    for name,item in entries.items():
        if name in unused: continue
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
        # an installed map is the same with or without its unused scenery entries (a file of another size has no
        # digest here and an image has no clean one: None would match None, and another image of the same name would
        # pass for the installed one)
        if sha is not None and sha in (item['sha256'], item.get('clean_sha256')):
            continue
        changes.append(name)
        if old == name and name.startswith('maps/') and sha:
            updates[name] = sha
        else:
            conflicts.append(name)
    for m in details:
        m['conflicts']=[f for f in m['files'] if f in conflicts]
        m['update']=m['files'][0] in updates
    return dict(maps=details,files=entries,bytes=expanded,zip_bytes=path.stat().st_size,unused=unused,
                changes=sorted(changes),updates=sorted(updates),previous=updates,conflicts=sorted(conflicts),
                skipped=skipped[:100],skipped_total=len(skipped))
