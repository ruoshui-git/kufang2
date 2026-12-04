FROM ghcr.io/astral-sh/uv:0.13.7 AS uv
FROM python:3.12-slim-bookworm
COPY --from=uv /uv /bin/uv
ENV UV_PYTHON_DOWNLOADS=never UV_LINK_MODE=copy PYTHONDONTWRITEBYTECODE=1 \
    PATH="/opt/kufang/.venv/bin:$PATH"
WORKDIR /opt/kufang
COPY pyproject.toml uv.lock ./
RUN uv sync --locked --no-dev --no-install-project --no-cache
COPY p3a_django p3a_django/
COPY tests tests/
USER 65532:65532
EXPOSE 8330
CMD ["gunicorn", "--bind", "0.0.0.0:8330", "--workers", "2", "--threads", "4", "--timeout", "45", "--no-control-socket", "p3a_django.wsgi:application"]
