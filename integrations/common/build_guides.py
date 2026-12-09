"""Write common/core.md into every integration guide between the taskman-core markers (run after editing core.md)."""
from pathlib import Path
root = Path(__file__).resolve().parent.parent
core = (root / 'common' / 'core.md').read_text(encoding='utf-8').strip()
start, end = '<!-- taskman-core:start (generated from integrations/common/core.md) -->', '<!-- taskman-core:end -->'
for rel in ['skills/claude/taskman/SKILL.md', 'skills/local-model/taskman/SKILL.md', 'gemini-gem/GEM-INSTRUCTIONS.md', 'gemini-cli-extension/GEMINI.md']:
    p = root / rel
    s = p.read_text(encoding='utf-8')
    block = f'{start}\n{core}\n{end}'
    if start in s:
        s = s[:s.index(start)] + block + s[s.index(end) + len(end):]
    else:
        s = s.rstrip() + '\n\n' + block + '\n'
    p.write_text(s, encoding='utf-8')
    print('updated', rel)
