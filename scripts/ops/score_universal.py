"""Score only synthetic sources. Extractors never see expected addresses or values."""
import csv
import json
import re
import shutil
import sys
from collections import Counter
from decimal import Decimal, ROUND_HALF_UP
from functools import cache
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/corpus'))
import universal


@cache
def fixtures():
    entries = universal.load()
    qualified = [entry | {'group': 'overlay' if entry['legacy'] else 'common',
                          'split': 'hard' if entry['hard'] else entry['split']}
                 for entry in entries.values() if 'structure' in entry]
    return sorted(qualified, key=lambda f: f['legacy'])


def stage(directory):
    folder = directory / 'inputs'
    folder.mkdir()
    folder.chmod(0o755)
    index = []
    for item in fixtures():
        name = item['code'] + '.' + item['source_format']
        base = universal.ROOT / ('estimates' if item['legacy'] else 'common')
        source = base / 'sources' / (name + '.gz')
        if source.is_symlink() or source.stat().st_size > 1024 ** 2:
            raise ValueError('Invalid corpus member')
        target = folder / source.name
        shutil.copyfile(source, target)
        target.chmod(0o444)
        index.append({k: item[k] for k in ['code', 'source_format', 'sha256', 'size_bytes']})
    print(json.dumps(index))


def read(path):
    rows = [json.loads(line) for line in path.read_text().splitlines()]
    if not rows or [r['code'] for r in rows] != [f['code'] for f in fixtures()]:
        raise ValueError('Incomplete corpus report')
    return rows


if __name__ == '__main__' and sys.argv[2:] == ['--inputs']:
    stage(Path(sys.argv[1]))
    sys.exit()


def cell_match(value, event, *, shared=None, style=0, raw=None):
    if event is None:
        return False
    _, _, kind, observed_style, formula, literal, _ = event
    if observed_style != str(style):
        return False
    if shared is not None:
        return kind == 's' and literal == str(shared) and formula is None
    if raw is not None:
        return kind == 'n' and literal == raw and formula == (value.get('formula') if isinstance(value, dict) else None)
    if isinstance(value, dict):
        if 'error' in value:
            return kind == 'e' and literal == value['error'] and formula is None
        if 'blank' in value:
            return kind == 'n' and formula is None and literal is None
        return (kind == 'n' and formula == value['formula']
                and literal == (None if value['cache'] is None else str(value['cache'])))
    return kind == ('inlineStr' if isinstance(value, str) else 'n') and literal == str(value) and formula is None


def counts(results, name):
    return {name: sum(results), name + '_expected': len(results)}


def structure(source, gold):
    """Compare physical addresses and their payloads separately, in source order."""
    ir = source.get('ir', {})
    parts, values, numbers, geometry, cells_word, outside = [], [], [], [], [], 0
    shared, styles = [], []
    inventory = source.get('inventory')
    records = inventory.get('parts', []) if isinstance(inventory, dict) else ir.get('parts', [])
    xml = ir.get('xml') or {}
    for i, part in enumerate(gold['parts']):
        got = records[i] if i < len(records) else {}
        address = part['address']
        present = got.get('address') == address
        if 'fields' in part:
            xpath = '/'.join(tag + '[1]' if tag and not tag.endswith(']') else tag for tag in address.split('/'))
            parts.append(any(key.startswith(xpath + '/') for key in xml))
            for key, value in part['fields'].items():
                values.append(xml.get(f'{xpath}/{key}[1]') == value)
                if key in ('Consumption', 'PriceCur', 'PriceTotalCur'):
                    numbers.append(values[-1])
        elif 'rows' in part:
            sheet = ir['sheets'][i] if i < len(ir.get('sheets', [])) else {}
            outside += int(not present)
            present = sheet.get('name') == part['name'] and address == f'sheet:{i+1}'
            events = sheet.get('observations', [])
            hidden_rows = [int(e[1]) for e in events if e[0] == 'hidden_row']
            hidden_cols = [c for e in events if e[0] == 'hidden_columns' for c in range(int(e[1]), int(e[2])+1)]
            merges = [e[1] for e in events if e[0] == 'merge']
            parts.append(present and sheet.get('state') == part['visibility']
                         and merges == part['merged'] and hidden_rows == part.get('hidden_rows', [])
                         and hidden_cols == part.get('hidden_columns', []))
            cells = {e[1]: e for e in events if e[0] == 'cell'}
            grid = next((p['rows'] for p in ir.get('parts', []) if p['address'] == address), {})
            for row, columns in part['rows'].items():
                for column, value in enumerate(columns):
                    if value is not None:
                        coordinate = chr(65+column) + row
                        index = part.get('shared_refs', {}).get(coordinate)
                        style = part.get('styles', {}).get(coordinate, 0)
                        raw = part.get('raw_numbers', {}).get(coordinate)
                        event = cells.get(coordinate)
                        values.append(present and cell_match(value, event, shared=index, style=style, raw=raw))
                        if index is not None:
                            resolved = grid.get(row, {}).get(str(column+1)) if grid else None
                            if not grid and ir.get('supplement'):
                                resolved = ir['supplement'].get(str(i+1), {}).get(row, {}).get(str(column+1))
                            shared.append(values[-1] and resolved == gold['shared_strings'][index])
                        if style:
                            styles.append(present and event is not None and event[3] == str(style))
                        if isinstance(value, (float, int)) or isinstance(value, dict) and value.get('cache') is not None:
                            numbers.append(values[-1])
        elif 'blocks' in part:
            parts.append(present)
            geo = got.get('geometry') or {}
            if 'rotation' in part:
                _, _, width, height = part['media_box']
                if part['rotation'] % 180:
                    width, height = height, width
                geometry.append((geo.get('rotation'), geo.get('width'), geo.get('height')) == (part['rotation'], width, height))
            lines = got.get('rows') or {}
            for table in part.get('tables', []):
                for number, row in enumerate(table['rows'], table['start_block']):
                    found = lines.get(str(number), {})
                    cells_word.extend(present and found.get(str(k)) == v for k, v in enumerate(row, 1))
            for b, (x, y, text) in enumerate(part['blocks']):
                line = ' '.join(lines.get(str(b + 1), {}).values())
                values.append(present and line.split() == text.split())
                if x is not None:
                    # A text origin is a baseline, not the top-left corner of the first glyph.
                    if part['rotation'] == 90:
                        x, y = y, x
                    elif part['rotation'] == 0:
                        y = height - y
                    else:
                        raise ValueError('Unknown coordinate frame')
                    geometry.append(values[-1] and any(w[0] == b and w[1] == 0 and abs(w[3]-x) <= 1
                                                       and w[4] <= y <= w[6] for w in geo.get('words', [])))
            geometry.extend(False for _ in part.get('images', []) + part.get('vectors', []))
        else:
            parts.append(present and all(k in got and got[k] == v for k, v in part.items()))
    links = Counter(map(tuple, gold.get('links', [])))
    found = Counter(map(tuple, ir.get('links', [])))
    return (counts(parts, 'parts') | counts(values, 'values') | counts(numbers, 'numeric_values')
            | counts(shared, 'resolved_strings') | counts(styles, 'style_refs')
            | counts(cells_word, 'word_cells') | counts(geometry, 'geometry')
            | {'outside_grid': outside, 'links': sum((links & found).values()),
               'links_expected': sum(links.values()), 'links_fp': sum((found - links).values())})


def region_score(plan, gold):
    # Archives have a member inventory, never a hypothesis to bill.
    want = Counter((a['analyzer'], tuple(r['addresses'])) for a in gold if a['analyzer'] != 'archive' for r in a['regions'])
    got = Counter((r['analyzer'], tuple(r['addresses'])) for r in plan if r['analyzer'] != 'unknown')
    forbidden = {kind for a in gold for kind in a.get('forbid', [])}
    return {'tp': sum((want & got).values()), 'fp': sum((got - want).values()), 'fn': sum((want - got).values()),
            'forbidden': sum(n for (kind, _), n in got.items() if kind in forbidden),
            'unknown': sum(r['analyzer'] == 'unknown' for r in plan)}


def normalize_term(term):
    address = term['address']
    if address.startswith('sheet:'):
        sheet, span = address.split('!')
        left, right = span.split(':')
        if left == right:
            address = sheet + '!' + left
    result = {'address': address, 'term': term['category']}
    if term['category'] == 'term':
        result.update(term='deadline', days=term['duration_value'], calendar=term['calendar_kind'] == 'calendar_days')
    if term['category'] in ('customer', 'contractor'):
        result['name'] = term.get('party_name')
    if term['category'] in ('amount', 'security'):
        result.update(amount=term.get('payment_amount'), unit_address=term.get('unit_address'))
        if term.get('currency') == 'RUB':
            result['unit'] = 'руб.'
    if term['category'] == 'liability':
        result.update(term='penalty', amount=term.get('payment_amount'))
        if term.get('currency') == 'RUB' or re.search(r'руб(?:ль|ля|лей)?\b|₽', term.get('action', ''), re.I):
            result['unit'] = 'руб.'
    return result


def scalar_equal(value, observed):
    if observed is None:
        return False
    if isinstance(value, list):
        return isinstance(observed, list) and len(value) == len(observed) and all(scalar_equal(v, w) for v, w in zip(value, observed))
    if isinstance(value, (float, int)) and not isinstance(value, bool):
        return Decimal(str(value)) == Decimal(str(observed))
    return value == observed


def facts(ir, gold):
    """No credit for a correct price in a different row or in a neighbouring hypothesis."""
    matched, numeric, expected, actual = Counter(), [], Counter(), Counter()
    resources = []
    sets = {'estimate': ir.get('estimates', []), 'contract_draft': ir.get('contracts', []), 'schedule': ir.get('schedules', []),
            'tech_spec': ir.get('requirements', []), 'specification': ir.get('specifications', [])}
    for kind, analyzed in sets.items():
        actual[kind] = sum(len(table['rows']) for table in analyzed)
        for a in gold:
            if a['analyzer'] != kind:
                continue
            for i, region in enumerate(a['regions']):
                table = analyzed[i] if i < len(analyzed) else {}
                rows = table.get('rows', []) if table.get('addresses') == region['addresses'] else []
                if kind == 'estimate':
                    actual_resources = table.get('resources', []) if table.get('addresses') == region['addresses'] else []
                    for n, resource in enumerate(region.get('resources', [])):
                        got = actual_resources[n] if n < len(actual_resources) else {}
                        resources.append(any(r['address'] == resource['owner'] for r in rows)
                                         and all(scalar_equal(v, got.get(k)) for k, v in resource.items()))
                for j, row in enumerate(region['rows']):
                    observed = rows[j] if j < len(rows) else {}
                    if observed and kind == 'contract_draft':
                        observed = normalize_term(observed)
                    expected[kind] += 1
                    same = all(observed.get(key) == row.get(key) for key in ('address', 'name', 'term'))
                    numeric.extend(same and scalar_equal(value, observed.get(key)) for key, value in row.items()
                                   if type(value) in (int, float))
                    matched[kind] += same and all(scalar_equal(v, observed.get(k)) for k, v in row.items())
    return {k + suffix: count[k] for k in sets for count, suffix in
            ((matched, ''), (expected, '_expected'), (actual, '_found'))} | counts(numeric, 'numbers') | counts(resources, 'resources')


def native_materials(ir, gold):
    # Separate check by Item ordinal. The native DTO does not carry an XPath.
    ok = []
    native = ir.get('native', [])
    for i, part in enumerate(gold['parts']):
        if 'fields' not in part:
            continue
        material = part['fields']
        row = native[i] if i < len(native) else {}
        fields = {'num': 'Num', 'name': 'Name', 'code': 'Code', 'unit': 'Unit', 'quantity': 'Consumption',
                  'price_per_unit_cur': 'PriceCur', 'price_cur': 'PriceTotalCur'}
        ok.append(all(row.get(key) == material[field] for key, field in fields.items())
                  and row.get('is_deductible') is (material['IsReturnMat'] == 'true'))
    return counts(ok, 'native_materials')


def audit_arithmetic(restored):
    """An additional consumer of replayed values. No source files, formulas or parser gold."""
    rows = []
    for table in restored.get('estimates', []):
        for r in [*table['rows'], *table.get('resources', [])]:
            if 'base_price' in r:
                rows.extend([(r['quantity'], r['base_price'], r['base_amount']), (r['base_amount'], r['index'], r['amount'])])
            else:
                rows.append((r['quantity'], r['price'], r['amount']))
    rows.extend((r['quantity'], r['price_per_unit_cur'], r['price_cur']) for r in restored.get('native', []))
    checks = [None not in row and (Decimal(row[0]) * Decimal(row[1])).quantize(Decimal('.01'), ROUND_HALF_UP)
              == Decimal(row[2]) for row in rows]
    return counts(checks, 'arithmetic')


def flow_replay(recovered, analyses, source_format):
    """Track the independent flow parser, distinct from the regional extractors."""
    items = (recovered.get('flow') or {}).get('items', [])
    expected = [row for a in analyses if source_format in ('pdf', 'doc', 'docx', 'rtf', 'odt') and a['analyzer'] == 'estimate'
                for region in a['regions'] for row in region['rows']]
    fields = {'quantity': 'quantity', 'price': 'unit_price_curr', 'amount': 'total_price_curr'}
    checks, numbers = [], []
    for i, gold in enumerate(expected):
        row = items[i] if i < len(items) else {}
        # DOCX gold follows the native table, before a converter wraps header lines.
        logical = row.get('word_cells', {}).get('name') if source_format == 'docx' else None
        span = (logical or row.get('geometry_spans', {}).get('name') or row.get('cells', {}).get('name')
                or [row.get('spans', {}).get('name')])[0]
        address = f'page:{span[0]+1}/block:{span[1]+1}' if span else None
        match = address == gold['address'] and all(row.get(k) == gold[k] for k in ('name', 'unit'))
        ok = [match and scalar_equal(gold[k], row.get(v)) for k, v in fields.items()]
        numbers.extend(ok)
        checks.append(all(ok))
    return counts(checks, 'flow') | counts(numbers, 'flow_numbers') | {'flow_found': len(items)}


def archive_replay(source, recovered, gold, source_format):
    """Compare the complete inventory to direct inspection and the independent labels."""
    want = source_format == 'zip'
    actual = recovered.get('archive') or {}
    members = actual.get('parts', [])
    expected = gold['parts'] if want else []
    hits = [i < len(members) and all(k in members[i] and members[i][k] == v for k, v in part.items())
            for i, part in enumerate(expected)]
    exact = (want and source.get('detected') == source_format and bool(members) and actual == source.get('inventory') and actual.get('coverage') == gold['coverage']
             and actual.get('gaps') == gold.get('gaps', []) and all(hits) and len(members) == len(expected))
    return counts(hits, 'archive_parts') | {'inventory_same': int(exact), 'inventory_same_expected': int(want)}


def project_package(package, snapshots):
    """Read-only audit of versions, attachment provenance and supersession inside one procurement."""
    versions, active, duplicates = {}, {}, 0
    for version in package['sources']:
        ref, revision, code = version['version'], version['revision'], version['code']
        record = snapshots[code]
        sha, ir = record['source'], record.get('ir', {})
        if not ir or ref in versions:
            raise ValueError('Missing IR or duplicate version')
        if 'parent' in version:
            parent = versions[version['parent']]['code']
            inventory = snapshots[parent]['ir'].get('archive') or {}
            entries = [m for m in inventory.get('parts', []) if m['address'] == version['address']]
            if len(entries) != 1 or entries[0].get('sha256') != sha or entries[0].get('status') not in ('read', 'duplicate'):
                raise ValueError('Unverified attachment')
        if 'supersedes' in version:
            prior = versions[version['supersedes']]
            if revision <= prior['revision'] or active.get(prior['sha'], (None,))[0] != version['supersedes']:
                raise ValueError('Unexpected predecessor')
            del active[prior['sha']]
        versions[ref] = dict(version, sha=sha)
        rows = [row for estimate in ir['estimates'] for row in estimate['rows']]
        if rows:
            if sha in active:
                duplicates += 1
            else:
                active[sha] = (ref, sum(Decimal(row['amount']) for row in rows))
    return {'active': [ref for ref, _ in active.values()], 'total': sum(total for _, total in active.values()),
            'duplicates': duplicates}


def check_packages(replayed):
    index = {r['code']: r for r in replayed}
    ok = []
    for package in universal.read(universal.ROOT / 'common/packages.json'):
        try:
            got = project_package(package, index)
        except (KeyError, ValueError):
            ok.append(False)
            continue
        ok.append(got['active'] == package['active'] and got['total'] == Decimal(str(package['expected_total'])))
    print(sum(ok), '/', len(ok), 'verified packages from restored IR')
    return bool(ok) and all(ok)


def replay_status(ir, recovered):
    if ir != recovered:
        return 'different'
    if not ir:
        return 'no_ir'
    if ir.get('archive') and ir['archive'].get('parts'):
        return 'same'
    if not any(row for part in ir['parts'] for row in part['rows']) and not ir['native']:
        return 'empty'
    return 'same'


def score(fixture, source, replay):
    if any(row['source'] != fixture['sha256'] or row['code'] != fixture['code'] for row in (source, replay)):
        raise ValueError('Unexpected source')
    ir = source.get('ir', {})
    recovered = replay.get('ir', {})
    gold, analyses = fixture['structure'], fixture['labels']
    inventory = source.get('inventory')
    gaps = source['gaps'] + ir.get('gaps', [])
    if isinstance(inventory, dict):
        gaps.extend(g['reason'] for g in inventory['gaps'])
    result = {'code': fixture['code'], 'group': fixture['group'], 'split': fixture['split'],
              'format': source.get('detected'), 'purposes': '+'.join(a['analyzer'] for a in analyses),
              'stop': source.get('stop', ''), 'gaps': '|'.join(dict.fromkeys(gaps)), 'coverage_gold': gold['coverage']}
    result.update(structure(source, gold))
    result.update(region_score(ir.get('plan', []), analyses))
    result.update(facts(ir, analyses))
    for label, content in (('preview', ir), ('replay_preview', recovered)):
        candidate = facts(content | {'estimates': content.get('preview', [])}, analyses)
        result[label] = candidate['estimate']
        result[label + '_expected'] = candidate['estimate_expected']
        # Keep unpriced checks separate from the admission and publication metrics.
        unpriced = [a | {'regions': [r for r in a['regions'] if r['rows'] and all(
            set(row) == {'address', 'name', 'unit', 'quantity'} for row in r['rows'])]}
                    for a in analyses if a['analyzer'] == 'estimate']
        quantities = facts({'estimates': content.get('quantities', [])}, unpriced)
        result[label + '_quantities_expected'] = quantities['estimate_expected']
        result[label + '_quantities'] = quantities['estimate']
        result[label + '_quantities_found'] = quantities['estimate_found']
    result.update(native_materials(ir, gold))
    result.update(audit_arithmetic(recovered))
    result.update(archive_replay(source, recovered, gold, fixture['source_format']))
    result.update(flow_replay(recovered, analyses, fixture['source_format']))
    replayed = facts(recovered, analyses)
    for key in ('estimate', 'contract_draft', 'schedule', 'tech_spec', 'specification', 'numbers', 'resources'):
        result['replay_' + key] = replayed[key]
        result['replay_' + key + '_expected'] = replayed[key + '_expected']
    if source.get('workbook') != replay.get('workbook'):
        raise ValueError('private workbook digest mismatch')
    status = replay_status(ir, recovered)
    result.update(replay=status, empty_plan=int(status == 'same' and not any(r['analyzer'] != 'unknown' for r in ir['plan'])),
                  bytes_same=int(status == 'same' and recovered['bytes']),
                  source_bytes=fixture['size_bytes'], inline_bytes=source.get('compressed', 0),
                  wall_us=source['wall_us'], cpu_us=source['cpu_us'], peak=source['peak'], replay_us=replay['wall_us'])
    return result


def strict_losses(row):
    """Retain the original exhaustive comparison, including intentionally unsupported cases."""
    reasons = []
    if row['replay'] != 'same':
        reasons.append('replay.' + row['replay'])
    if not (row['bytes_same'] or row['inventory_same']):
        reasons.append('missing_readback')
    for name in ('outside_grid', 'fp', 'fn', 'forbidden', 'links_fp'):
        if row[name]:
            reasons.append(name)
    for suffix in ('_expected', '_found'):
        reasons.extend(name for name, n in row.items() if name.endswith(suffix) and row[name[:-len(suffix)]] != n)
    return reasons


def gap_observed(gap, content):
    """A gap must be evidenced at its own address, independently of the top-level status."""
    if gap in (content.get('archive') or {}).get('gaps', []):
        return True
    m = re.fullmatch(r'sheet:([1-9][0-9]*)!([A-Z]+[1-9][0-9]*)', gap['address'])
    if not m or len(content.get('sheets', [])) < int(m[1]):
        return False
    events = content['sheets'][int(m[1])-1].get('observations', [])
    cells = [e for e in events if e[0] == 'cell' and e[1] == m[2]]
    if len(cells) != 1:
        return False
    _, _, kind, _, formula, value, _ = cells[0]
    if gap['reason'] == 'cell_error':
        return kind == 'e' and bool(value)
    return (gap['reason'] == 'external_reference_without_cache' and value is None
            and bool(re.search(r'\[[0-9]+\]', formula or '')))


def quantity_evidence(content, structure_gold, label):
    # A numerically correct quantity is insufficient when it used a different pair of dimensions.
    tables = content.get('quantities', [])
    for i, region in enumerate(label['regions']):
        rows = tables[i]['rows'] if i < len(tables) and tables[i]['addresses'] == region['addresses'] else []
        for j, row in enumerate(region['rows']):
            sheet, address = row['address'].split('!')
            number = re.match(r'[A-Z]+([0-9]+)', address)[1]
            formula = sheet + '!' + region['columns']['quantity'] + number
            refs = [b for a, b in structure_gold['links'] if a == formula]
            yield (len(refs) == 2 and j < len(rows) and rows[j].get('dimensions') == refs
                   and all(scalar_equal(value, rows[j].get(key)) for key, value in row.items()))


def subject_readback(fixture, content):
    """Choose the declared consumer before examining its output. No fallback to a better score."""
    gold = fixture['structure']
    checks = {}
    for label in fixture['labels']:
        kind = label['analyzer']
        if kind in ('archive', 'unknown'):
            continue
        reader = label.get('reader', kind)
        expected = sum(len(r['rows']) for r in label['regions'])
        if reader == 'vor_dimensions':
            matched = sum(quantity_evidence(content, gold, label))
            found = sum(len(t['rows']) for t in content.get('quantities', []))
        elif reader == 'native_materials':
            matched = native_materials(content, gold)['native_materials']
            found = len(content.get('native', []))
        elif reader == 'flow':
            metrics = flow_replay(content, [label], fixture['source_format'])
            matched, found = metrics['flow'], metrics['flow_found']
        elif reader in ('estimate', 'rate_review', 'contract_draft', 'schedule', 'tech_spec', 'specification'):
            evidence = content if reader != 'rate_review' else content | {'estimates': content.get('preview', [])}
            metrics = facts(evidence, [label])
            matched, found = metrics[kind], metrics[kind + '_found']
        else:
            checks[reader] = dict(status='unmeasured', expected=expected)
            continue
        checks[reader] = dict(status='match' if expected and expected == matched == found else 'mismatch',
                              expected=expected, matched=matched, found=found)
    return checks


def acceptance(fixture, source, replay, row):
    """Separate restored evidence, structural completeness, negative controls and consumer results."""
    gold = fixture['structure']
    recovered = replay.get('ir', {})
    actual = source.get('ir', {})
    stop = gold.get('expected_stop')
    rejected = (source.get('stop') == stop and not actual and not recovered
                and not replay.get('stop') and not replay.get('workbook')) if stop else None
    # A consumer regression can change its rows while the canonical IR is unchanged.
    canonical = bool(re.fullmatch('[0-9a-f]{64}', actual.get('sha', '')) and actual['sha'] == recovered.get('sha'))
    if fixture['source_format'] == 'zip':
        stored = canonical and bool(recovered.get('archive')) and actual.get('archive') == recovered['archive']
    else:
        stored = canonical and bool(actual.get('bytes')) and bool(recovered.get('bytes'))
    if fixture['source_format'] == 'xlsx':
        stored = stored and bool(source.get('workbook')) and source['workbook'] == replay.get('workbook')
    evidence = structure({'ir': recovered, 'inventory': recovered.get('archive')}, gold)
    structural_losses = [k[:-9] for k, v in evidence.items() if k.endswith('_expected') and v != evidence[k[:-9]]]
    structural_losses.extend(k for k in ('links_fp', 'outside_grid') if evidence[k])
    missing_gaps = [g for g in gold.get('gaps', []) if not gap_observed(g, recovered)] if not stop else []
    partial = gold['coverage'] == 'partial'
    if stop:
        status = 'expected_rejection' if rejected else 'incorrect_rejection'
    elif not stored:
        status = 'missing_readback'
    elif missing_gaps:
        status = 'missing_gap_evidence'
    elif not gold['parts'] or structural_losses or (row['gaps'] and not partial) or row['replay'] == 'empty':
        status = 'incomplete'
    else:
        status = 'partial_as_expected' if partial else 'covered'
    checks = subject_readback(fixture, recovered)
    forbidden = {k for a in fixture['labels'] for k in a.get('forbid', [])}
    banned_rows = sum(row[k + '_found'] for k in ('estimate', 'schedule', 'contract_draft', 'tech_spec', 'specification') if k in forbidden)
    if 'estimate' in forbidden:
        banned_rows += row['flow_found'] + sum(len(t['rows']) for t in recovered.get('preview', []))
    return dict(code=fixture['code'], split=fixture['split'], format=fixture['source_format'],
                coverage=gold['coverage'], outcome=status, readback=stored, expected_rejection=rejected,
                structural_losses=structural_losses, missing_gaps=missing_gaps, reported_gaps=row['gaps'],
                strict_losses=strict_losses(row), restored_readers=checks, forbidden_rows=banned_rows,
                regional_estimate_rows=sum(len(t['rows']) for t in recovered.get('estimates', [])),
                publication='not_measured')


def acceptance_report(cases, packages_ok):
    reasons = Counter(r for case in cases for r in case['strict_losses'])
    outcomes = Counter(case['outcome'] for case in cases)
    readers = {}
    for case in cases:
        for name, result in case['restored_readers'].items():
            totals = readers.setdefault(name, Counter())
            totals[result['status']] += 1
            totals.update({k: result[k] for k in ('matched', 'expected', 'found') if k in result})
    return dict(schema='universal-acceptance/1', packages=packages_ok, strict=packages_ok and not reasons,
                readbacks=sum(c['readback'] for c in cases), outcomes=outcomes, strict_losses=reasons,
                restored_readers=readers, cases=cases)


def compare(directory):
    restored = read(directory / 'restore.jsonl')
    inputs = list(zip(fixtures(), read(directory / 'measurement.jsonl'), restored, strict=True))
    rows = [score(*args) for args in inputs]
    with (directory / 'comparison.csv').open('w', newline='') as output:
        writer = csv.DictWriter(output, fieldnames=list(rows[0]), lineterminator='\n')
        writer.writeheader()
        writer.writerows(rows)
    print(len(rows), 'fixtures,', sum(r['replay'] == 'same' for r in rows), 'identical nonempty IR reads')
    packages_ok = check_packages(restored)
    cases = [acceptance(*args, row) for args, row in zip(inputs, rows, strict=True)]
    report = acceptance_report(cases, packages_ok)
    (directory / 'acceptance.json').write_text(json.dumps(report, ensure_ascii=False, indent=2) + '\n')
    print('Structural outcomes', dict(report['outcomes']))
    return int(not report['strict'])


if __name__ == '__main__':
    sys.exit(compare(Path(sys.argv[1])))
