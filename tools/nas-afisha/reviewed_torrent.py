"""Opt-in discovery of an already reviewed, rights-cleared, single-file v1 release.
Only allowlisted HTTPS endpoints are fetched; DSM receives a trackerless pinned magnet.
"""
import hashlib
import json
import re
from urllib.parse import urlsplit

HEX = re.compile(r"[0-9a-f]{40}", re.ASCII)
NAME = re.compile(r"[\w ()\[\].-]{1,160}\.(?:mp4|mkv)", re.I)
MAG = re.compile(r"magnet:\?xt=urn:btih:([0-9a-fA-F]{40})", re.ASCII)

def endpoint(url, hosts):
    if not isinstance(url, str) or not url.isascii() or len(url)>2048:
        raise ValueError("invalid release endpoint")
    u=urlsplit(url)
    if (u.scheme!="https" or u.hostname not in hosts or u.netloc!=u.hostname or
        not re.fullmatch(r"/[a-zA-Z0-9._~/-]+",u.path) or
        any(p in ("",".","..") for p in u.path[1:].split("/")) or
        any(c in url for c in ("?","#","\r","\n","\t"," "))):
        raise ValueError("invalid release endpoint")
    return url

def _decode(buf):
    # Strict v1 bencode with depth, item and response-size limits. Capture the raw
    # top-level info dictionary span (the hash is NOT of re-encoded JSON).
    if not isinstance(buf,bytes) or len(buf)>2_000_000: raise ValueError("metainfo size")
    i=n=0; span=[]
    def take(depth):
        nonlocal i,n
        n+=1
        if depth>16 or n>12000 or i>=len(buf): raise ValueError("invalid metainfo")
        c=buf[i:i+1]
        if c in (b"l",b"d"):
            i+=1; obj=[] if c==b"l" else {};previous=None
            while i<len(buf) and buf[i:i+1]!=b"e":
                if c==b"l":obj.append(take(depth+1));continue
                k=take(depth+1)
                if not isinstance(k,bytes) or (previous is not None and k<=previous):
                    raise ValueError("invalid metainfo key")
                previous=k; begin=i; obj[k]=take(depth+1)
                if depth==0 and k==b"info":span.append(buf[begin:i])
            if i>=len(buf):raise ValueError("truncated metainfo")
            i+=1;return obj
        if c==b"i":
            stop=buf.find(b"e",i+1,i+24); raw=buf[i+1:stop]
            if stop<0 or not re.fullmatch(rb"0|-?[1-9][0-9]{0,18}",raw):raise ValueError("integer")
            i=stop+1;return int(raw)
        stop=buf.find(b":",i,i+10);raw=buf[i:stop]
        if stop<0 or not re.fullmatch(rb"0|[1-9][0-9]{0,6}",raw):raise ValueError("length")
        size=int(raw);i=stop+1
        if i+size>len(buf):raise ValueError("truncated bytes")
        i+=size;return buf[i-size:i]
    obj=take(0)
    if i!=len(buf) or not isinstance(obj,dict) or len(span)!=1 or not isinstance(obj[b"info"],dict):
        raise ValueError("invalid metainfo root")
    return obj[b"info"],span[0]

def metainfo_hash(raw,name,size):
    info,span=_decode(raw)
    if set(info)-{b"name",b"length",b"pieces",b"piece length",b"private"}:
        raise ValueError("unexpected or multifile/hybrid metainfo")
    piece=info.get(b"piece length"); pieces=info.get(b"pieces")
    if (info.get(b"private",0)!=0 or info.get(b"name")!=name.encode() or info.get(b"length")!=size or
        type(piece) is not int or not 16384<=piece<=16777216 or piece & (piece-1) or
        not isinstance(pieces,bytes) or len(pieces)!=20*((size+piece-1)//piece)):
        raise ValueError("release metadata mismatch")
    return hashlib.sha1(span).hexdigest()

def resolve(record,hosts,get):
    # The local owner manifest, not a remote API or page, authorizes the swarm.
    spec=record.get("torrent")
    if not isinstance(spec,dict) or spec.get("single_file_public_reviewed") is not True:return None
    pin=spec.get("btih");name=spec.get("filename")
    if not isinstance(pin,str) or not HEX.fullmatch(pin) or not isinstance(name,str) or not NAME.fullmatch(name) or name.startswith("."):
        return None
    url=endpoint(spec.get("lookup_url"),hosts)
    response=json.loads(get(url))
    if not isinstance(response,dict):raise ValueError("release not found")
    if set(response)=={"magnet"} and isinstance(response["magnet"],str):
        match=MAG.fullmatch(response["magnet"])
        got=match.group(1).lower() if match else None
    elif set(response)=={"torrent_url"}:
        got=metainfo_hash(get(endpoint(response["torrent_url"],hosts)),name,record["bytes"])
    else: raise ValueError("unsupported release response")
    if got!=pin:raise ValueError("release not pinned")
    return dict(record,url="magnet:?xt=urn:btih:"+pin),name
