import io
import json
import runpy
import sys
from contextlib import redirect_stdout


LetterRecord = runpy.run_path(sys.argv[1])["LetterRecord"]
pages = {}


class TracedRecord(LetterRecord):
    in_allocation = False

    def draw_cells(self, lines, heights, start, end, height, header, continued, repeated_height):
        self.in_allocation = not header
        try:
            super().draw_cells(lines, heights, start, end, height, header, continued, repeated_height)
        finally:
            self.in_allocation = False

    def draw_line(self, line, x, y):
        super().draw_line(line, x, y)
        if self.in_allocation:
            # Pango's byte offsets identify exactly the part drawn on this page.
            text = line.layout.get_text().encode()
            part = text[line.start_index:line.start_index + line.length].decode()
            pages.setdefault(self.page, []).append(part)


document = json.load(sys.stdin)
with redirect_stdout(io.TextIOWrapper(io.BytesIO())):
    TracedRecord(document).render()
json.dump(list(pages.values()), sys.stdout)
