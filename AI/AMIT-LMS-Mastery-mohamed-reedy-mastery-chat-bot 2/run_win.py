"""مشغّل الخدمة على ويندوز.

بيعالج مشكلتين خاصتين بويندوز:

1. psycopg في الوضع غير المتزامن مش بيشتغل مع ProactorEventLoop، و uvicorn
   بيفرضه على ويندوز (uvicorn/loops/asyncio.py: asyncio_loop_factory)، فبنبني
   السيرفر بنفسنا ونشغّله على SelectorEventLoop.

2. الترميز الافتراضي للكونسول (cp1252) مش بيستحمل الرموز اللي في ردود الشات
   زي "—"، فأي سطر لوج فيه رمز زي ده كان بيرمي UnicodeEncodeError ويرجّع
   الطلب كله 400.

    python run_win.py
"""

import asyncio
import sys

# لازم يتظبط قبل ما أي لوج يتكتب.
for stream in (sys.stdout, sys.stderr):
    if hasattr(stream, "reconfigure"):
        stream.reconfigure(encoding="utf-8", errors="replace")

import uvicorn  # noqa: E402  (بعد ضبط الترميز عن قصد)

HOST = "127.0.0.1"
PORT = 8001


def main() -> None:
    config = uvicorn.Config("app.main:app", host=HOST, port=PORT, loop="asyncio")
    server = uvicorn.Server(config)

    if sys.platform == "win32":
        asyncio.run(server.serve(), loop_factory=asyncio.SelectorEventLoop)
    else:
        server.run()


if __name__ == "__main__":
    main()
