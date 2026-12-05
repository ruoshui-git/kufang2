import sys

from weasyprint import HTML


def deny_url(_url):
    raise ValueError("External assets are disabled")


HTML(string=sys.stdin.read(), url_fetcher=deny_url).write_pdf(sys.stdout.buffer)
