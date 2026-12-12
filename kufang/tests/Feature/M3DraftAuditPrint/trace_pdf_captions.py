import io
import json
import runpy
import sys
from contextlib import redirect_stdout

LetterRecord = runpy.run_path(sys.argv[1])["LetterRecord"]


class TracedRecord(LetterRecord):
    def paragraph(self, text, size=9, bold=False):
        self.captions.append(str(text))

    def render(self):
        self.captions = []
        with redirect_stdout(io.TextIOWrapper(io.BytesIO())):
            super().render()
        return self.captions


document = json.load(sys.stdin)
with redirect_stdout(io.TextIOWrapper(io.BytesIO())):
    captions = TracedRecord(document).render()
print(json.dumps(captions, ensure_ascii=False))
