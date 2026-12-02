#!/usr/bin/env python3
"""
Antrian browser: HANYA SATU crawler yang memakai browser pada satu waktu (Playwright: Instagram/Threads/Facebook/X; Pydoll: TikTok),
supaya pemakaian RAM tidak melonjak. Berlaku untuk ▶ Run, crawl komentar, cron, dan perintah manual.

Giliran sesuai urutan datang (FIFO). Tiap peminta punya berkas tiket di data/browser_queue/ yang dikunci (flock) selama prosesnya hidup;
tiket proses yang mati otomatis dibuang, jadi antrian tidak bisa macet. PHP membaca tiket yang sama untuk menampilkan status.
Pengaturan: BROWSER_QUEUE=0 mematikan antrian; BROWSER_QUEUE_WAIT = batas menunggu (detik).
"""
from __future__ import annotations

import fcntl
import json
import os
import time

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def data_dir() -> str:
    return (os.environ.get("ANALISAAS_DATA_DIR") or os.environ.get("TIKTOK_DATA_DIR") or "").strip() or os.path.join(ROOT, "data")


def queue_dir() -> str:
    return os.path.join(data_dir(), "browser_queue")


def enabled() -> bool:
    return (os.environ.get("BROWSER_QUEUE") or "1").strip() != "0"


def wait_limit(default: int) -> int:
    try:
        return max(0, min(3600, int((os.environ.get("BROWSER_QUEUE_WAIT") or "").strip() or default)))
    except ValueError:
        return default


def tickets() -> list[dict]:
    """Tiket yang prosesnya masih hidup, urut dari yang paling dulu datang. Tiket mati dihapus."""
    try:
        names = sorted(n for n in os.listdir(queue_dir()) if n.endswith(".json"))
    except OSError:
        return []
    out = []
    for n in names:
        path = os.path.join(queue_dir(), n)
        try:
            fh = open(path, "r", encoding="utf-8")
        except OSError:
            continue
        with fh:
            try:
                fcntl.flock(fh, fcntl.LOCK_SH | fcntl.LOCK_NB)
            except OSError:   # dikunci pemiliknya: masih hidup
                try:
                    info = json.loads(fh.read() or "{}")
                except ValueError:
                    info = {}
                out.append({**info, "name": n})
                continue
            try:
                os.unlink(path)
            except OSError:
                pass
    return out


class Turn:
    """Satu giliran memakai browser."""

    def __init__(self, label: str):
        self.label = label
        self.name = f"{time.time_ns():020d}-{os.getpid()}.json"
        self.fh = None
        self.waited = 0.0

    def _write(self, state: str) -> None:
        self.fh.seek(0)
        self.fh.truncate()
        json.dump({"label": self.label, "state": state, "since": int(time.time()), "pid": os.getpid()}, self.fh)
        self.fh.flush()

    def _create(self) -> None:
        d = queue_dir()
        os.makedirs(d, mode=0o775, exist_ok=True)
        tmp = os.path.join(d, self.name + ".tmp")
        self.fh = open(tmp, "w+", encoding="utf-8")
        fcntl.flock(self.fh, fcntl.LOCK_EX)   # dikunci SEBELUM terlihat sebagai tiket
        self._write("waiting")
        os.rename(tmp, os.path.join(d, self.name))

    def acquire(self, wait: float, on_wait=None, poll: float = 1.0) -> bool:
        """Tunggu giliran paling lama `wait` detik. on_wait(label_yang_sedang_jalan) dipanggil sekali bila harus menunggu."""
        if not enabled():
            return True
        self._create()
        start = time.time()
        told = False
        while True:
            live = tickets()
            ahead = [t for t in live if t["name"] < self.name or t.get("state") == "active" and t["name"] != self.name]
            if not ahead:
                self._write("active")
                self.waited = time.time() - start
                # dua proses bisa menjadi 'active' bila tiket dibuat nyaris bersamaan: yang datang belakangan mengalah
                if not [t for t in tickets() if t["name"] < self.name]:
                    return True
                self._write("waiting")
            if not told and on_wait:
                told = True
                on_wait(str((ahead or [{}])[0].get("label") or "crawler lain"))
            if time.time() - start >= wait:
                self.release()
                return False
            time.sleep(poll)

    def others_waiting(self) -> bool:
        return self.fh is not None and any(t["name"] != self.name for t in tickets())

    def release(self) -> None:
        if self.fh is None:
            return
        try:
            os.unlink(os.path.join(queue_dir(), self.name))
        except OSError:
            pass
        try:
            self.fh.close()
        except OSError:
            pass
        self.fh = None

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.release()
