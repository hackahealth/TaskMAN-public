"""Minimal Dart lexer for string literals (with interpolation), comments; used by the l10n codemod."""
import re
FA=re.compile('[\u0600-\u06FF]')
IDENT=re.compile(r'[A-Za-z_][A-Za-z0-9_]*')

class Lit:
    def __init__(s,start,end,raw,quote,parts): s.start,s.end,s.raw,s.quote,s.parts=start,end,raw,quote,parts
    # parts: list of ('t',text_src) | ('i',expr_src,kind) kind: 'simple'|'brace'
    def has_fa(s): return any(p[0]=='t' and FA.search(p[1]) for p in s.parts)
    def has_interp(s): return any(p[0]=='i' for p in s.parts)

def scan(src):
    """returns (literals, masked) for top level of src"""
    lits=[]; m=list(src); i=0; n=len(src)
    def blank(a,b):
        for k in range(a,b):
            if m[k]!='\n': m[k]=' '
    while i<n:
        c=src[i]
        if src.startswith('//',i):
            j=src.find('\n',i); j=n if j<0 else j; blank(i,j); i=j; continue
        if src.startswith('/*',i):
            j=src.find('*/',i+2); j=n if j<0 else j+2; blank(i,j); i=j; continue
        raw=False; st=i
        if c=='r' and i+1<n and src[i+1] in '\'"' and (i==0 or not (src[i-1].isalnum() or src[i-1]=='_')):
            raw=True; i+=1; c=src[i]
        if c in '\'"':
            q=src[i:i+3] if src[i:i+3] in ("'''",'"""') else c
            i+=len(q); parts=[]; buf=i
            while i<n:
                if not raw and src[i]=='\\': i+=2; continue
                if src.startswith(q,i): break
                if not raw and src[i]=='$':
                    if src[i+1]=='{':
                        parts.append(('t',src[buf:i])); j=i+2; depth=1
                        # find matching brace, string aware
                        while j<n and depth:
                            ch=src[j]
                            if ch in '\'"' or (ch=='r' and src[j+1] in '\'"'):
                                sub,_=scan_one(src,j); j=sub; continue
                            if ch=='{': depth+=1
                            elif ch=='}': depth-=1
                            j+=1
                        parts.append(('i',src[i+2:j-1],'brace')); i=j; buf=i; continue
                    mm=IDENT.match(src,i+1)
                    if mm:
                        parts.append(('t',src[buf:i])); parts.append(('i',mm.group(0),'simple')); i=mm.end(); buf=i; continue
                i+=1
            parts.append(('t',src[buf:i])); i+=len(q)
            lits.append(Lit(st,i,raw,q,parts)); blank(st+1,i-1); continue
        i+=1
    return lits,''.join(m)

def scan_one(src,j):
    """end index of the string literal starting at j"""
    raw=False
    if src[j]=='r': raw=True; j+=1
    q=src[j:j+3] if src[j:j+3] in ("'''",'"""') else src[j]
    i=j+len(q); n=len(src)
    while i<n:
        if not raw and src[i]=='\\': i+=2; continue
        if src.startswith(q,i): return i+len(q),None
        if not raw and src[i]=='$' and src[i+1]=='{':
            k=i+2; depth=1
            while k<n and depth:
                ch=src[k]
                if ch in '\'"': k,_=scan_one(src,k); continue
                if ch=='{': depth+=1
                elif ch=='}': depth-=1
                k+=1
            i=k; continue
        i+=1
    return n,None

def unescape(t):
    out=[]; i=0
    while i<len(t):
        if t[i]=='\\' and i+1<len(t):
            c=t[i+1]; out.append({'n':'\n','t':'\t','r':'\r'}.get(c,c)); i+=2
        else: out.append(t[i]); i+=1
    return ''.join(out)

def dart(s):
    return "'"+s.replace('\\','\\\\').replace("'","\\'").replace('$','\\$').replace('\n','\\n')+"'"


# ---- check: every interface string used with .tr / .trArgs has an English entry in lib/l10n_en.dart ----
import glob, json, sys


def value(lit):
    t = ''.join(p[1] for p in lit.parts if p[0] == 't')
    if lit.raw:
        return t
    out, i = [], 0
    while i < len(t):
        if t[i] == '\\' and i + 1 < len(t):
            out.append({'n': '\n', 't': '\t'}.get(t[i + 1], t[i + 1]))
            i += 2
        else:
            out.append(t[i])
            i += 1
    return ''.join(out)


def keys_of(src, keys):
    lits, _ = scan(src)
    for n, l in enumerate(lits):
        for p in l.parts:
            if p[0] == 'i' and p[2] == 'brace':
                keys_of(p[1], keys)
        rest = src[l.end:]
        if re.match(r'\.tr(Args\(|\b)', rest):
            keys.add(value(l))
        elif re.match(r'\s*\)\.tr(Args\(|\b)', rest):
            group, k = [l], n - 1
            while k >= 0 and src[lits[k].end:group[0].start].strip() == '':
                group.insert(0, lits[k])
                k -= 1
            keys.add(''.join(value(x) for x in group))


def main():
    used = set()
    for f in glob.glob('lib/**/*.dart', recursive=True):
        if not f.endswith('l10n_en.dart'):
            keys_of(open(f, encoding='utf-8').read(), used)
    table, _ = scan(open('lib/l10n_en.dart', encoding='utf-8').read())
    have = {value(l) for l in table[0::2]}
    missing = sorted(used - have)
    print(f'{len(used)} interface strings, {len(have)} English entries, {len(missing)} missing, {len(have - used)} unused')
    for k in missing:
        print('MISSING', json.dumps(k, ensure_ascii=False))
    sys.exit(1 if missing else 0)


if __name__ == '__main__':
    main()
