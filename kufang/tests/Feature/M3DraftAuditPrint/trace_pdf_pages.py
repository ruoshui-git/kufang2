import io
import json
import runpy
import sys
from contextlib import redirect_stdout


LetterRecord = runpy.run_path(sys.argv[1])["LetterRecord"]
pages = {}


class TracedRecord(LetterRecord):
    def draw_cells(self, lines, heights, start, end, height, header, continued, repeated_height):
        super().draw_cells(lines, heights, start, end, height, header, continued, repeated_height)
        if not header and start == 0:
            pages.setdefault(self.page, []).append(
                [lines[column][0].layout.get_text() for column in (0, 3)]
            )


document = json.load(sys.stdin)
with redirect_stdout(io.TextIOWrapper(io.BytesIO())):
    TracedRecord(document).render()
json.dump(list(pages.values()), sys.stdout)
