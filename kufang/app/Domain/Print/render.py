import json
import sys

import cairo
import gi

gi.require_version("Pango", "1.0")
gi.require_version("PangoCairo", "1.0")
from gi.repository import Pango, PangoCairo


WIDTH, HEIGHT = 612, 792
MARGIN = 40
BOTTOM = HEIGHT - MARGIN
CONTENT = WIDTH - 2 * MARGIN
COLUMNS = (94, 82, 82, 72, 69, 133)
PAD = 4
INK = (0.09, 0.13, 0.12)
RULE = (0.63, 0.69, 0.67)
TINT = (0.92, 0.95, 0.93)


class LetterRecord:
    TITLES = {
        "receipt": "入库单", "issue": "出库单", "transfer": "调拨单", "checkout": "借出单", "distribution": "出库单",
        "settle": "归还结算单", "settlement": "归还结算单", "count": "盘点单",
        "damage": "损坏登记单", "repair": "修复单", "dispose": "处置单", "loss": "盘亏单",
        "stock_loss": "盘亏单", "reverse": "撤销单", "correction": "更正单", "provenance": "补充说明单",
        "custody_recovery": "收回单", "opening": "期初单", "opening_declaration": "期初单",
    }

    def __init__(self, document):
        self.doc = document
        self.display_title = self.TITLES.get(document.get("type"), "业务单据")
        self.surface = cairo.PDFSurface(sys.stdout.buffer, WIDTH, HEIGHT)
        self.surface.set_metadata(cairo.PDF_METADATA_TITLE, self.display_title)
        self.context = cairo.Context(self.surface)
        self.page = 0
        self.y = MARGIN
        self.new_page()

    def layout(self, text, width, size, bold=False):
        layout = PangoCairo.create_layout(self.context)
        layout.set_text(str(text), -1)
        layout.set_width(round(width * Pango.SCALE))
        layout.set_wrap(Pango.WrapMode.WORD_CHAR)
        font = Pango.FontDescription("Noto Sans CJK SC")
        font.set_absolute_size(size * Pango.SCALE)
        if bold:
            font.set_weight(Pango.Weight.BOLD)
        layout.set_font_description(font)
        return layout

    def draw_line(self, line, x, y):
        _, logical = line.get_extents()
        self.context.set_source_rgb(*INK)
        self.context.move_to(x - logical.x / Pango.SCALE, y - logical.y / Pango.SCALE)
        PangoCairo.show_layout_line(self.context, line)

    def new_page(self, repeat_table=False):
        if self.page:
            self.surface.show_page()
        self.page += 1
        self.y = MARGIN
        state = self.layout(self.doc["stateLabel"], 180, 10, True)
        page_number = self.layout(str(self.page), 50, 9)
        self.draw_line(state.get_line_readonly(0), MARGIN, 19)
        self.draw_line(page_number.get_line_readonly(0), WIDTH - MARGIN - 24, BOTTOM + 12)
        if repeat_table:
            self.table_row(self.doc["headings"], header=True)

    def paragraph(self, text, size=9, bold=False):
        layout = self.layout(text, CONTENT, size, bold)
        for line in layout.get_lines_readonly():
            height = self.line_height(line)
            if self.y + height > BOTTOM:
                self.new_page()
            self.draw_line(line, MARGIN, self.y)
            self.y += height
        self.y += 3

    @staticmethod
    def line_height(line):
        return line.get_extents()[1].height / Pango.SCALE

    def table_row(self, values, header=False):
        layouts = [
            self.layout(value, width - 2 * PAD, 8.6, header)
            for value, width in zip(values, COLUMNS, strict=True)
        ]
        lines = [layout.get_lines_readonly() for layout in layouts]
        heights = [
            max(self.line_height(column[index]) for column in lines if index < len(column))
            for index in range(max(map(len, lines)))
        ]
        start = 0
        while start < len(heights):
            continued = [column[:1] if i in (0, 3, 4) else []
                         for i, column in enumerate(lines)] if start and not header else []
            repeated_height = max((sum(map(self.line_height, column)) for column in continued), default=0)
            if self.y + repeated_height + 2 * PAD + heights[start] > BOTTOM:
                self.new_page(repeat_table=not header)
            # The initial lines remain part of the original content. Repeat
            # the identifying prefix of an exceptionally long label.
            end = start
            height = 2 * PAD + repeated_height
            while end < len(heights) and self.y + height + heights[end] <= BOTTOM:
                height += heights[end]
                end += 1
            self.draw_cells(lines, heights, start, end, height, header, continued, repeated_height)
            self.y += height
            start = end

    def draw_cells(self, lines, heights, start, end, height, header, continued, repeated_height):
        x = MARGIN
        for column_index, (column, width) in enumerate(zip(lines, COLUMNS, strict=True)):
            self.context.rectangle(x, self.y, width, height)
            if header:
                self.context.set_source_rgb(*TINT)
                self.context.fill_preserve()
            self.context.set_source_rgb(*RULE)
            self.context.set_line_width(0.45)
            self.context.stroke()
            y = self.y + PAD
            if continued:
                for line in continued[column_index]:
                    self.draw_line(line, x + PAD, y)
                    y += self.line_height(line)
            y = self.y + PAD + repeated_height
            for index in range(start, end):
                if index < len(column):
                    self.draw_line(column[index], x + PAD, y)
                y += heights[index]
            x += width

    def render(self):
        doc = self.doc
        if doc["kind"] == "event":
            self.paragraph(self.display_title + " " + doc["id"], 19, True)
            self.paragraph(self.display_title + " · " + doc["stateLabel"], 10, True)
        else:
            self.paragraph(self.display_title, 19, True)
        top = {"编号": doc["id"], "生效时间": doc["effectiveAt"] or "待入账"}
        if doc["version"] is not None:
            top["保存版本"] = doc["version"]
        if doc["reviewDigest"]:
            top["审核摘要"] = doc["reviewDigest"]
        for label, value in (top | doc["details"]).items():
            if label == "原始凭证":
                label = "原始单据"
            self.paragraph(f"{label}　{value}")
        if doc["rows"]:
            self.y += 8
            self.table_row(doc["headings"], header=True)
            for row in doc["rows"]:
                self.table_row(row)
        self.y += 20
        self.paragraph("签名 ___________________________　　日期 __________________")
        self.surface.finish()


if __name__ == "__main__":
    LetterRecord(json.load(sys.stdin)).render()
