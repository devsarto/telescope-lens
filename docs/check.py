"""Checks that the guides name only what is in the code, leave out no table, column or setting, and have no dead link or picture."""
import json, pathlib, re, sys

root = pathlib.Path(__file__).resolve().parent.parent
wrong = []


def must(ok, text):
    if not ok:
        wrong.append(text)


def data(page):
    return json.loads(re.search(r'<script type="application/json" id="data">(.*?)</script>', (root / 'docs' / page).read_text(), re.S)[1])


def has(file, name):
    path = root / file
    if not path.is_file():
        return False
    text = path.read_text()
    return not name or re.search(r'^func (\([^)]*\) )?' + name + r'[\[(]' if file.endswith('.go') else r'function &?' + name + r'\(', text, re.M) is not None


def columns():
    tables = {}
    text = (root / 'core/internal/db/schema.go').read_text()
    for name, body in re.findall(r'CREATE TABLE (\w+) \((.*?)\n\t\) STRICT', text, re.S):
        tables[name] = set(re.findall(r'^\t\t([a-z_]+) +[A-Z]', body, re.M))
    for name, column in re.findall(r'ALTER TABLE (\w+) ADD COLUMN (\w+)', text):
        tables[name].add(column)
    return tables


def architecture():
    page, tables = data('architecture.html'), columns()
    state = [s['key'] for s in page['state']]
    for flow in page['flows']:
        for step in flow['steps']:
            must(has(step['file'], step['fn']), f"{flow['id']}: no {step['fn']} in {step['file']}")
            for part in filter(None, step['data'].split('; ')):
                table, names = part.split(': ')
                for name in names.split(', '):
                    must(name in tables.get(table, ()) or table == 'state' and name in state, f"{flow['id']}: {table} has no {name}")
    for task in page['change']:
        for file, name in task['files']:
            must(has(file, name), f"{task['title']}: no {name} in {file}")
    shown = {t['name']: {c['name'] for c in t['columns']} for t in page['tables']}
    must(shown == tables, f'tables and columns differ: {[(t, shown.get(t, set()) ^ tables.get(t, set())) for t in shown.keys() | tables.keys()]}')
    for file in [c['file'] for t in page['tables'] for c in t['columns']] + [s['file'] for s in page['state']]:
        must(has(file, ''), f'no {file}')
    code = '\n'.join(p.read_text() for p in (root / 'core').rglob('*.go') if not p.name.endswith('_test.go'))
    for key in state:
        must(f'"{key}"' in code, f'nothing writes {key}')
    used = set(re.findall(r'key\w* *= *"((?:alert|backup|cron|deploy|http|inbox|issue|metric|session|user)\.[a-z_.]*)"', code))
    must(used <= set(state), f'state has more: {used - set(state)}')


def guide():
    text = (root / 'docs/guide.html').read_text()
    page = data('guide.html')
    settings = set(re.findall(r"env\('(LENS_\w+)'", (root / 'sdk/laravel/config/lens.php').read_text()))
    shown = {s['name'] for s in page['settings']}
    must(shown == settings, f'settings differ: {shown ^ settings}')
    commands = {m for p in (root / 'sdk/laravel/src/Console').glob('*.php') for m in re.findall(r"signature = '(lens:\w+)", p.read_text())}
    must(set(re.findall(r'lens:\w+', text)) == commands, f"commands differ: {set(re.findall(r'lens:[a-z]+', text)) ^ commands}")
    core = '\n'.join(p.read_text() for p in (root / 'core/cmd/lensd').glob('*.go'))
    for word in re.findall(r'lensd (connection|backup|restore|maps|user|mcp)\b', text):
        must(f'"{word}"' in core, f'lensd has no {word}')
    must(set(re.findall(r'LENS_[A-Z_]+', text)) <= settings, f"unknown settings: {set(re.findall(r'LENS_[A-Z_]+', text)) - settings}")


def anchor(title):
    return re.sub(r'[^\w\- ]', '', re.sub(r'\[([^]]*)\]\([^)]*\)', r'\1', title).strip().lower()).replace(' ', '-')


def texts():
    settings = set(re.findall(r"env\('(LENS_\w+)'", (root / 'sdk/laravel/config/lens.php').read_text()))
    commands = {m for p in (root / 'sdk/laravel/src/Console').glob('*.php') for m in re.findall(r"signature = '(lens:\w+)", p.read_text())}
    must(set(re.findall(r'^\| `(LENS_\w+)`', (root / 'docs/settings.md').read_text(), re.M)) == settings, 'docs/settings.md has not exactly the settings of config/lens.php')
    for page in [*root.glob('*.md'), *(root / 'docs').glob('*.md')]:
        text, name = page.read_text(), page.name
        must(set(re.findall(r'\bLENS_[A-Z_]*[A-Z]\b', text)) <= settings, f"{name}: unknown settings {set(re.findall(r'LENS_[A-Z_]*[A-Z]', text)) - settings}")
        must(set(re.findall(r'\blens:[a-z]+', text)) <= commands, f"{name}: unknown commands {set(re.findall(r'lens:[a-z]+', text)) - commands}")
        for link in re.findall(r'\]\(([^)\s]+)\)|(?:src|href|srcset)="([^"]+)"', text):
            link = ''.join(link)
            if re.match(r'https?:', link):
                continue
            file, _, part = link.partition('#')
            target = (page.parent / file).resolve() if file else page
            must(target.exists(), f'{name}: no {link}')
            if part and target.suffix == '.md' and target.exists():
                must(part in map(anchor, re.findall(r'^#+ (.+)$', target.read_text(), re.M)), f'{name}: no heading for {link}')


for check in (architecture, guide, texts):
    check()
print('\n'.join(wrong) or 'The guides agree with the code.')
sys.exit(bool(wrong))
