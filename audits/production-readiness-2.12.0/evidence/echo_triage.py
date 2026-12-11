import sys, re
safe = r'(h|h_wbr|htmlspecialchars|to_int|intval|count|number_format|json_encode|rawurlencode|csrf_field|max|min|round|abs|strlen|mb_strlen|t)'
def strip(e):
    prev = None
    while prev != e:
        prev = e
        e = re.sub(safe + r'\(([^()]|\([^()]*\))*\)', 'S', e)
        e = re.sub(r"\((int|float|bool)\)\s*\$[\w\[\]'\"\->]+", 'S', e)
    return e
keep = []
for l in sys.stdin:
    c, loc, expr = l.rstrip('\n').split('\t', 2)
    if c != 'REVIEW':
        continue
    s = strip(expr)
    if not re.findall(r'\$[A-Za-z_]\w*', s):
        continue
    keep.append(f'{loc}\t{expr[:200]}')
print('\n'.join(keep))
print(len(keep), file=sys.stderr)
