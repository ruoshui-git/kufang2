import os

# This service does not use Django signing or Django's session middleware.
SECRET_KEY = os.environ.get("KUFANG_DJANGO_KEY", "unused-in-disposable-harness")
ROOT_URLCONF = "p3a_django.http"
ALLOWED_HOSTS = ["localhost", "127.0.0.1", "testserver"]
USE_TZ = True
TIME_ZONE = "UTC"
DATA_UPLOAD_MAX_MEMORY_SIZE = 16 * 1024 * 1024
DATABASES = {
    "default": {
        "ENGINE": "django.db.backends.postgresql",
        "NAME": os.environ.get("KUFANG_DB_NAME", "kufang"),
        "USER": os.environ.get("KUFANG_DB_USER", "p3a_runtime"),
        "PASSWORD": os.environ.get("KUFANG_DB_PASSWORD", ""),
        "HOST": os.environ.get("KUFANG_DB_HOST", "db"),
        "PORT": os.environ.get("KUFANG_DB_PORT", "5432"),
        "CONN_MAX_AGE": 60,
        "OPTIONS": {
            "assume_role": "kufang_app",
            "options": "-c search_path=kufang,public -c timezone=UTC -c lock_timeout=10s"
            " -c statement_timeout=30s",
        },
    }
}
