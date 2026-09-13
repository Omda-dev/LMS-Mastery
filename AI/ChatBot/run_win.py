"""Windows service runner.

Fixes Windows-specific issues:
1. psycopg async mode requires SelectorEventLoop.
2. Forces UTF-8 console encoding to avoid UnicodeEncodeError.
"""

import asyncio
import sys

# Configure console encoding before logging starts.
for stream in (sys.stdout, sys.stderr):
    if hasattr(stream, "reconfigure"):
        stream.reconfigure(encoding="utf-8", errors="replace")

import uvicorn  # noqa: E402

HOST = "127.0.0.1"
PORT = 8001


def main() -> None:
    if sys.platform == "win32":
        asyncio.set_event_loop_policy(
            asyncio.WindowsSelectorEventLoopPolicy()
        )

    config = uvicorn.Config(
        "app.main:app",
        host=HOST,
        port=PORT,
        loop="asyncio",
    )

    server = uvicorn.Server(config)
    asyncio.run(server.serve())


if __name__ == "__main__":
    main()