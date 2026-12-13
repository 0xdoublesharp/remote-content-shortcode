"""Check the tracked tree, including dotfiles. No checkout history required."""
import posixpath
import re
import subprocess
import unittest
from pathlib import Path, PurePosixPath
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[1]


def tracked():
    names = subprocess.check_output(['git', 'ls-files', '-z'], cwd=ROOT)
    return {p.decode() for p in names.split(b'\0') if p}


def banned(name):
    return any(re.search(r'(?:^|[._ -])(?:plans?|planning|archives?|archived)(?:$|[._ -])', part)
               for part in PurePosixPath(name.casefold()).parts[:-1])


def is_doc(name):
    p = PurePosixPath(name.casefold())
    return (p.suffix in {'.md', '.markdown', '.mdx', '.mdc', '.rules'}
            or p.name in {'.cursorrules', '.windsurfrules', '.clinerules'}
            or any(folder in '/' + p.as_posix() for folder in
                   ('/.cursor/rules/', '/.claude/rules/', '/.github/instructions/', '/.windsurf/rules/')))


def check_links(files, docs):
    errors = []
    pending = ['AGENTS.md', 'README.md']
    visited = set()
    while pending:
        name = pending.pop()
        if name in visited:
            continue
        visited.add(name)
        if name not in docs:
            errors.append(f'missing entry point: {name}')
            continue
        for href in re.findall(r'\]\(([^)\s]+)\)', docs[name]):
            link = urlsplit(href)
            repo = '/0xdoublesharp/remote-content-shortcode/blob/main/'
            if link.netloc == 'github.com' and link.path.startswith(repo):
                target = unquote(link.path[len(repo):])
            elif link.scheme or link.netloc or not link.path:
                continue
            else:
                target = posixpath.normpath(posixpath.join(posixpath.dirname(name), unquote(link.path)))
            if target not in files:
                errors.append(f'{name} -> missing {target}')
            elif target in docs:
                pending.append(target)
    return errors + [f'unlinked: {name}' for name in sorted(docs.keys() - visited)]


class Policy(unittest.TestCase):
    def test_no_tracked_plans_or_archives(self):
        self.assertEqual([], sorted(filter(banned, tracked())))

    def test_path_components(self):
        for name in ('plans/a.md', 'docs/Archived/f.txt', '.agents/.plans/file', 'foo/ARCHIVES/.keep',
                     'notes/release-plans/a', 'old/archive-2025/b'):
            self.assertTrue(banned(name), name)
        self.assertFalse(banned('docs/planet/archiver.py'))

    def test_unreachable_cycles_and_missing_links(self):
        docs = {'AGENTS.md': '[test](test.php)', 'README.md': '[guide](docs/help.md#x)',
                'docs/help.md': '[home](../README.md)', '.cursor/rules/a.mdc': '[self](a.mdc)'}
        self.assertEqual(['AGENTS.md -> missing test.php', 'unlinked: .cursor/rules/a.mdc'],
                         check_links(set(docs), docs))

    def test_packaged_links_to_executable_examples(self):
        docs = {'AGENTS.md': '', 'README.md': '[install](readme.txt)',
                'readme.txt': '[example](https://github.com/0xdoublesharp/remote-content-shortcode/blob/main/tests/example.php)'}
        self.assertEqual(['readme.txt -> missing tests/example.php'], check_links(set(docs), docs))
        self.assertEqual([], check_links(set(docs) | {'tests/example.php'}, docs))

    def test_guidance(self):
        files = tracked()
        docs = {name: (ROOT / name).read_text() for name in files if is_doc(name)}
        self.assertEqual([], check_links(files, {**docs, 'readme.txt': (ROOT / 'readme.txt').read_text()}))
        self.assertLessEqual(len(docs['AGENTS.md'].encode()), 900)
        self.assertLessEqual(sum(len(s.encode()) for s in docs.values()), 8192)


if __name__ == '__main__':
    unittest.main()
