"""Metadata hints for sampling, never evidence of identity or file contents."""

import hashlib
import re
import unicodedata

_IDENTIFIER = re.compile(r'(?<![a-z0-9])(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-f]{16,})(?![a-z0-9])')
_ARCHIVES = set('zip rar 7z tar gz bz2 xz tgz cab arj lzh zst iso ace'.split())
_FORMATS = _ARCHIVES | set(
    'pdf djvu xls xlsx xlsb xlsm csv ods odt doc docx docm ppt pptx pptm rtf '
    'png jpg jpeg tif tiff bmp webp gif xml gge gsfx gsf arps txt json sig p7s '
    'dwg dxf ifc rvt exe html htm bin dbf mdx dbt ini bak cer'.split()
)
_TRANSLIT = str.maketrans(dict(zip(
    'абвгдеёжзийклмнопрстуфхцчшщыэюя',
    'a b v g d e e zh z i y k l m n o p r s t u f kh ts ch sh shch y e yu ya'.split()
)))
# Soft and hard signs are commonly omitted from transliterated titles.
_TRANSLIT.update({ord('ь'): '', ord('ъ'): '', ord("'"): '', ord('’'): ''})

# Group order also decides the primary marker of a combined document.
_GROUPS = {
    'ks2': r'k ?[sc] 0?2',
    'ks3': r'k ?[sc] 0?3',
    'vor': r'v ?o ?r|vedomost[a-z]* obem[a-z]*(?: rabot[a-z]*)?',
    'lsr': r'l ?[sc] ?[rp]|ls|lok(?:al[a-z]*)? smet[a-z]*(?: rasch[a-z]*)?',
    'ssr': r's ?s ?rs{0,2}|svodn[a-z]* smet[a-z]*(?: rasch[a-z]*)?',
    'osr': r'o ?s ?r|obektn[a-z]* smet[a-z]*(?: rasch[a-z]*)?',
    'spec': r't ?z|te(?:kh|h)[a-z]* zadan[a-z]*|opisani[a-z]* obekt[a-z]* zakupki',
    'price': r'nm(?:ts|c)k|obosnovani[a-z]* (?:ts|c)en[a-z]*',
    'contract': r'kontrakt[a-z]*|dogovor[a-z]*|contract',
    'estimate': r'smet[a-z]*|estimate',
}
_MARKERS = {
    'rim': r'r ?i ?m|resursn[a-z]* indeksn[a-z]*(?: metod[a-z]*)?',
    'bim': r'b ?i ?m|bazisn[a-z]* indeksn[a-z]*(?: metod[a-z]*)?',
    'mds': r'm ?d ?s',
    'resource': r'resursn[a-z]* metod[a-z]*',
    'section': r'razdel[a-z]*|section',
    'stage': r'etap[a-z]*|stage',
    'phase': r'stadi[a-z]*|phase',
    'scan': r'skan[a-z]*|scan[a-z]*',
    'ocr': r'ocr|raspozn[a-z]*',
    'rotated': r'povernut[a-z]*|povorot[a-z]*|rotated',
    'continuation': r'prodolzhen[a-z]*|continuation',
    'hidden': r'skryt[a-z]*|hidden',
    'formula': r'formul[a-z]*',
    'headers': r'mnogourovnev[a-z]*|shapk[a-z]*|headers?',
    'embedded': r'vstroenn[a-z]*|embedded|ole',
}
_GROUP_RE = [(key, re.compile(rf'\b(?:{value})\b')) for key, value in _GROUPS.items()]
_MARKER_RE = [(key, re.compile(rf'\b(?:{value})\b')) for key, value in _MARKERS.items()]
_GENERIC = set(
    'n no nomer pril prilozhenie prilozheniya prilozheniye '
    'appendix attachment k dlya i v na ot dokument dokumenty document file fayl fail '
    'arkhiv archive img image foto scan skan skanirovanie kopiya copy list stranitsa'.split()
)
_ERROR_RE = {
    'empty': r'empty|zero.rows|no.positions|пуст',
    'false_positive': r'false.positive|ложн',
    'totals': r'total|итог',
    'orphan': r'orphan|missing.owner|без владельца',
    'incomplete': r'incomplete|неполн',
    'ocr': r'ocr',
    'protected': r'password|encrypt',
    'limit': r'too.large|limit|depth.exceeded|zip.bomb',
    'unreadable': r'unreadable|format.mismatch|unsupported|conversion.failed',
}


def _suffixes(name: str, declared: str, signals: set) -> tuple[str, str]:
    """Collapse numbered volumes and retain contradictory extension evidence."""
    name = name.strip(' .')
    declared = declared.strip(' .')
    volume = re.search(r'\.(?:part\d+\.(rar|zip|7z)|([rz])\d{2,3}|\d{3})$', name)
    outer = None
    if volume:
        signals.add('multipart')
        name = name[:volume.start()]
        outer = volume[1] or {'r': 'rar', 'z': 'zip'}.get(volume[2])
    if re.fullmatch(r'[rz]\d{2,3}|\d{3}', declared):
        signals.add('multipart')
        declared = {'r': 'rar', 'z': 'zip'}.get(declared[0], '')

    # Strip at most two known suffixes, e.g. table.xls.xlsx or file.pdf.sig.
    for _ in range(2):
        stem, dot, ext = name.rpartition('.')
        if not dot or ext.strip() not in _FORMATS:
            break
        if outer:
            signals.add('double_ext')
        outer = outer or ext.strip()
        name = stem.strip()
    if declared and outer and declared != outer:
        signals.add('ext_conflict')
    fmt = declared or outer or 'unknown'
    if fmt in _ARCHIVES or outer in _ARCHIVES:
        signals.add('archive')
    if fmt in {'gsfx', 'gge', 'arps'} or outer in {'gsfx', 'gge', 'arps'}:
        signals.add('native')
    if fmt in {'xlsm', 'docm', 'pptm'}:
        signals.add('macro')
    return name, fmt if fmt in _FORMATS or fmt == 'unknown' else 'other'


def _history(row: dict, signals: set) -> None:
    if row.get('parent_document_id') is not None:
        signals.add('attachment')
    if (row.get('archive_depth') or 0) > 1 or {'attachment', 'archive'} <= signals:
        signals.add('nested')
    for field, threshold, flag in (
        ('version_count', 2, 'versions'),
        ('page_count', 50, 'many_pages'),
        ('token_estimate', 50000, 'many_tokens'),
    ):
        if (row.get(field) or 0) >= threshold:
            signals.add(flag)
    error = str(row.get('error') or '').casefold()
    if error or row.get('status') in {'failed', 'unprocessable', 'error'}:
        signals.add('prior_error')
        signals.update(key for key, pattern in _ERROR_RE.items() if re.search(pattern, error))


def describe(row: dict) -> dict:
    """Return only fixed vocabulary flags and a fingerprint of the inferred family."""
    signals = set()
    name = unicodedata.normalize('NFKC', str(row.get('title') or '')).casefold()
    name, fmt = _suffixes(name, str(row.get('extension') or '').casefold(), signals)
    _history(row, signals)
    stem = _IDENTIFIER.sub(' ', name).translate(_TRANSLIT)
    text = ' '.join(re.findall(r'[a-z]+|[0-9]+', stem))
    if re.search(r'\b(?:smety|(?:neskolko|komplekt|[2-9]|\d{2}) smet|lsry)\b', text):
        signals.add('multiple')
    edition = r'\b(?:v(?= \d)|ver|versi[a-z]*|rev|red|redak[a-z]*|ispr[a-z]*|korr[a-z]*|final)\b'
    if re.search(edition, text):
        signals.add('revision')
        text = re.sub(edition, '', text)
    # Keep each ordinal paired with the relevant marker.
    ordinals = re.findall(r'\b(razdel|section|etap|stage|stadiya|phase) (?:no )?(\d+)\b', text)
    groups = []
    for key, pattern in _GROUP_RE:
        text, count = pattern.subn(' ', text)
        if count:
            groups.append(key)
            if count > 1 and key in {'lsr', 'osr', 'ssr', 'estimate'}:
                signals.add('multiple')
    if len(groups) > 1:
        signals.add('mixed')
    if len({'lsr', 'osr', 'ssr'}.intersection(groups)) > 1:
        signals.add('multiple')

    markers = []
    for key, pattern in _MARKER_RE:
        text, count = pattern.subn(' ', text)
        if count:
            markers.append(key)
            signals.add(key)
    if 'multiple' in signals:
        markers.append('multiple')
    numbers = sorted(marker + number for marker, number in ordinals)
    terms = sorted({t for t in text.split() if not t.isdigit() and t not in _GENERIC})
    vague = not groups and not numbers and not any(len(term) > 2 for term in terms)
    group = groups[0] if groups else ('archive' if 'archive' in signals else 'other')
    template = '|'.join(' '.join(part) for part in (groups, markers, numbers, terms))
    return {
        'family': hashlib.sha256(template.encode()).hexdigest()[:20],
        'format': fmt,
        'group': group,
        'signals': sorted(signals),
        'vague': vague,
    }
