import time
from contextlib import contextmanager
from typing import Generator

def current_ms() -> float:
    return time.time() * 1000

@contextmanager
def measure_latency() -> Generator[list[float], None, None]:
    """Context manager that captures elapsed milliseconds in a list.
    Usage:
        with measure_latency() as ms:
            do_work()
        elapsed = ms[0]
    """
    ms = [0.0]
    start = time.perf_counter()
    try:
        yield ms
    finally:
        ms[0] = (time.perf_counter() - start) * 1000
