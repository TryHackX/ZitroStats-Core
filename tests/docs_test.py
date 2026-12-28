"""The documents against the program: README.md names every command of the game with all its names
(the table of source_dll/zs_help.pas), the links between the documents lead somewhere, every place
that says which engines write the website's tables names all of them, both installation guides hold
the same, and the options of install.py they name exist."""
import re
import subprocess
import sys
import unittest
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
# comments, texts ('' inside one is a quote) and the signs that part the arguments of a call
TOKENS = re.compile(r"\{.*?\}|'(?:[^']|'')*'|[\w+\-]+|[()\[\],;]", re.S)


def calls(source):
    """the calls of the table, each as its name and its arguments (texts without their quotes)"""
    name, arguments, depth = '', [], 0
    for token in TOKENS.findall(source):
        if token[0] == '{':
            continue
        if not depth:
            if token == '(':
                depth, arguments = 1, ['']
            else:
                name = token
        elif token in '([':
            depth += 1
        elif token in ')]':
            depth -= 1
            if not depth:
                yield name, arguments
        elif token == ',':
            if depth == 1:
                arguments.append('')
        elif token[0] == "'":
            arguments[-1] += token[1:-1].replace("''", "'")


def commands():
    """every name a player can type: the command as it is written in the table, the others with ! or /"""
    source = (ROOT / 'source_dll' / 'zs_help.pas').read_text(encoding='utf-8')
    for name, a in calls(source.split('procedure BuildTable;', 1)[1].split('\nend;', 1)[0]):
        if name == 'Cmd':
            yield re.escape(a[1].split()[0])
            for other in ' '.join(a[5:7]).split():
                yield '[!/]' + re.escape(other.lstrip('!/'))
        elif name == 'Elsewhere' and a[1]:
            yield re.escape(a[1].split()[0])


def anchors(text):
    """the marks of the headings, as GitHub makes them"""
    seen = {}
    for title in re.findall(r'^#+ +(.*?)\s*$', re.sub(r'^(```|~~~).*?^\1', '', text, flags=re.S | re.M), re.M):
        mark = re.sub(r'[^\w\- ]', '', re.sub(r'\[(.*?)\]\(.*?\)', r'\1', title).lower()).replace(' ', '-')
        seen[mark] = seen.get(mark, -1) + 1
        yield mark + ('-%d' % seen[mark] if seen[mark] else '')


class DocsTest(unittest.TestCase):
    def test_every_command_is_in_the_readme(self):
        readme = (ROOT / 'README.md').read_text(encoding='utf-8')
        names = sorted(set(commands()))
        self.assertGreater(len(names), 150, 'the table was not read')
        missing = [n.replace('\\', '').replace('[!/]', '!') for n in names if not re.search(r'(?<![\w/])%s(?!\w)' % n, readme)]
        self.assertEqual(missing, [], 'not in README.md: ' + ' '.join(missing))

    def test_links_lead_somewhere(self):
        lost = []
        for page in sorted(ROOT.glob('*.md')) + sorted((ROOT / 'website').glob('*.md')) + sorted((ROOT / 'source_dll').glob('*.md')):
            text = re.sub(r'`[^`\n]*`', '', page.read_text(encoding='utf-8'))
            for link in re.findall(r'\]\(([^)\s]+)\)', text):
                if re.match(r'\w+:', link):
                    continue
                name, _, mark = link.partition('#')
                target = page.parent / name if name else page
                if not target.exists() or mark and mark not in anchors(target.read_text(encoding='utf-8')):
                    lost.append('%s: %s' % (page.relative_to(ROOT).as_posix(), link))
        self.assertEqual(lost, [], 'links to nothing: ' + ', '.join(lost))

    def test_both_guides_say_the_same(self):
        """INSTALL.md and INSTALL-PL.md: the chapters in the same order, the same commands, and the same names of files,
        settings and options; a word in <> is of the language"""
        def parts(name):
            text = (ROOT / name).read_text(encoding='utf-8')
            blocks = [re.sub(r'^ +', '', b, flags=re.M) for b in re.findall(r'^ *~~~\w+\n(.*?)^ *~~~$', text, re.S | re.M)]
            text = re.sub(r'^ *~~~.*?^ *~~~', '', text, flags=re.S | re.M)
            names = Counter(re.sub(r'<[^>]*>', '<>', n) for n in re.findall(r'`([^`\n]+)`', text))
            return [len(h) for h in re.findall(r'^(#+) ', text, re.M)], blocks, names
        (en, commands_en, names_en), (pl, commands_pl, names_pl) = parts('INSTALL.md'), parts('INSTALL-PL.md')
        self.assertEqual(en, pl, 'the chapters')
        self.assertGreater(len(commands_en), 10)
        self.assertEqual(commands_en, commands_pl)
        self.assertEqual((dict(names_en - names_pl), dict(names_pl - names_en)), ({}, {}), 'only in the English one, only in the Polish one')

    def test_the_options_of_the_installer(self):
        options, named = {}, 0
        for page in ('INSTALL.md', 'INSTALL-PL.md', 'README.md', 'REQUIREMENTS.md', 'website/README.md', 'Example-configs/README.txt'):
            text = (ROOT / page).read_text(encoding='utf-8')
            for command, rest in re.findall(r'install\.py ([a-z-]+)\b([^`\n]*)', text):
                if command not in options:
                    shown = subprocess.run([sys.executable, '-I', '-B', str(ROOT / 'install.py'), command, '--help'],
                                           capture_output=True, text=True, encoding='utf-8', errors='replace')
                    self.assertEqual(shown.returncode, 0, '%s: install.py %s' % (page, command))
                    options[command] = set(re.findall(r'--[a-z-]+', shown.stdout))
                for option in re.findall(r'(?<!\S)--[a-z-]+', rest):
                    named += 1
                    self.assertIn(option, options[command], '%s: install.py %s' % (page, command))
        self.assertGreater(named, 40)

    def test_the_engines_that_write_for_the_website(self):
        # mirror, and with WebsiteTables = 1 both others (source_dll/zs_config_read.inc, C.MySQLEnabled)
        said, short = 0, []
        for page in [ROOT / name for name in ('README.md', 'STATISTICS.md', 'REQUIREMENTS.md', 'settings.example.ini', 'website/README.md',
                                              'website/config.sample.php')] + sorted((ROOT / 'website/lib').glob('lang*.php')):
            text = re.sub(r'[`;/\s]+', ' ', page.read_text(encoding='utf-8'))
            for sentence in re.findall(r'mirror\W+(?:or |and |albo )?(?:Engine = )?mysql\b.{0,60}?(?:with|z) WebsiteTables', text):
                said += 1
                if 'mysql-primary' not in sentence:
                    short.append('%s: %s' % (page.relative_to(ROOT).as_posix(), sentence))
        self.assertGreater(said, 9, 'the sentences were not found')
        self.assertEqual(short, [], 'mysql-primary is missing: ' + ', '.join(short))


if __name__ == '__main__':
    unittest.main()
