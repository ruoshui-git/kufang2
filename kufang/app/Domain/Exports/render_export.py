import json
import sys

import cairo
import gi

gi.require_version("Pango", "1.0")
gi.require_version("PangoCairo", "1.0")
from gi.repository import Pango, PangoCairo


MARGIN = 32
PAD = 3
PAGE_LIMIT = 25
PAPER = {"letter": (612, 792), "a4": (595.28, 841.89)}


class PageLimit(Exception):
    pass


class ExportPdf:
    def __init__(self, metadata):
        paper = metadata["paper"]
        self.width, self.height = PAPER[paper["size"]]
        if paper["orientation"] == "landscape":
            self.width, self.height = self.height, self.width
        self.content_width = self.width - 2 * MARGIN
        self.bottom = self.height - MARGIN
        self.surface = cairo.PDFSurface(sys.stdout.buffer, self.width, self.height)
        self.surface.set_metadata(cairo.PDF_METADATA_TITLE, "报表导出")
        self.context = cairo.Context(self.surface)
        self.headings = None
        self.page = 0
        self.new_page()
        self.paragraph("报表导出", size=16, bold=True)
        for line in metadata["restrictions"]:
            self.paragraph(line)
        self.heading(metadata["headings"])

    def new_page(self):
        if self.page >= PAGE_LIMIT:
            raise PageLimit()
        if self.page:
            self.surface.show_page()
        self.page += 1
        self.y = MARGIN
        layout = self.layout(str(self.page), 32, 8)
        self.draw(layout.get_line_readonly(0), self.width - MARGIN - 20, self.bottom + 10)
        if self.headings:
            self.table(self.headings, header=True)

    def layout(self, text, width, size, bold=False):
        text = str(text)
        # This many mandatory breaks cannot fit in the page budget.
        if text.count("\n") > 4096:
            raise PageLimit()
        layout = PangoCairo.create_layout(self.context)
        layout.set_text(text, -1)
        layout.set_width(round(width * Pango.SCALE))
        layout.set_wrap(Pango.WrapMode.WORD_CHAR)
        font = Pango.FontDescription("Noto Sans CJK SC")
        font.set_absolute_size(size * Pango.SCALE)
        if bold:
            font.set_weight(Pango.Weight.BOLD)
        layout.set_font_description(font)
        return layout

    @staticmethod
    def line_height(line):
        return line.get_extents()[1].height / Pango.SCALE

    def draw(self, line, x, y):
        bounds = line.get_extents()[1]
        self.context.set_source_rgb(0.11, 0.14, 0.13)
        self.context.move_to(x - bounds.x / Pango.SCALE, y - bounds.y / Pango.SCALE)
        PangoCairo.show_layout_line(self.context, line)

    def paragraph(self, value, size=9, bold=False):
        layout = self.layout(value, self.content_width, size, bold)
        for line in layout.get_lines_readonly():
            height = self.line_height(line)
            if self.y + height > self.bottom:
                self.new_page()
            self.draw(line, MARGIN, self.y)
            self.y += height
        self.y += 4

    def heading(self, values):
        self.headings = None
        if self.bottom - self.y < 55:
            self.new_page()
        self.table(values, header=True)
        self.headings = values

    def table(self, values, header=False):
        width = self.content_width / len(values)
        if width <= 2 * PAD + 9:
            raise PageLimit()
        layouts = [self.layout(value, width - 2 * PAD, 8, header) for value in values]
        columns = [layout.get_lines_readonly() for layout in layouts]
        heights = [
            max(self.line_height(column[i]) for column in columns if i < len(column))
            for i in range(max(map(len, columns)))
        ]
        start = 0
        while start < len(heights):
            if self.y + 2 * PAD + heights[start] > self.bottom:
                self.new_page()
            end = start
            height = 2 * PAD
            while end < len(heights) and self.y + height + heights[end] <= self.bottom:
                height += heights[end]
                end += 1
            if end == start:
                raise PageLimit()
            for index, column in enumerate(columns):
                x = MARGIN + index * width
                self.context.rectangle(x, self.y, width, height)
                if header:
                    self.context.set_source_rgb(0.92, 0.95, 0.93)
                    self.context.fill_preserve()
                self.context.set_source_rgb(0.64, 0.69, 0.67)
                self.context.set_line_width(0.45)
                self.context.stroke()
                y = self.y + PAD
                for line in range(start, end):
                    if line < len(column):
                        self.draw(column[line], x + PAD, y)
                    y += heights[line]
            self.y += height
            start = end


try:
    pdf = ExportPdf(json.loads(sys.stdin.buffer.readline()))
    for line in sys.stdin.buffer:
        entry = json.loads(line)
        if "headings" in entry:
            pdf.headings = None
            pdf.paragraph("汇总", size=12, bold=True)
            pdf.heading(entry["headings"])
        elif "label" in entry:
            pdf.paragraph(entry["label"], bold=True)
        else:
            pdf.table(entry["row"])
    pdf.surface.finish()
except PageLimit:
    sys.exit(42)
