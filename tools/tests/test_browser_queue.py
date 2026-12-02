#!/usr/bin/env python3
"""Tes antrian browser (tools/browser_queue.py) dan protokolnya pada crawler. Tidak membuka browser.
Jalankan: python3 tools/tests/test_browser_queue.py"""
import contextlib, io, json, os, shutil, signal, subprocess, sys, tempfile, time

TOOLS = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..")
sys.path.insert(0, TOOLS)
TMP = tempfile.mkdtemp(prefix="bq_")
os.environ["ANALISAAS_DATA_DIR"] = TMP
os.environ.pop("BROWSER_QUEUE", None)
import browser_queue as bq  # noqa: E402

fail = 0


def t(name, ok, d=""):
    global fail
    print(("  PASS " if ok else "  FAIL ") + name + ("" if ok else f"  -> {d}"), flush=True)
    fail += 0 if ok else 1


WORKER = """
import sys, time, browser_queue as bq
t = bq.Turn(sys.argv[1])
if not t.acquire(30, poll=0.05): sys.exit(1)
with open(sys.argv[2], 'a') as f: f.write('masuk ' + sys.argv[1] + '\\n')
time.sleep(float(sys.argv[3]))
with open(sys.argv[2], 'a') as f: f.write('keluar ' + sys.argv[1] + '\\n')
t.release()
"""


def worker(label, log, secs):
    return subprocess.Popen([sys.executable, "-c", WORKER, label, log, str(secs)], env={**os.environ, "PYTHONPATH": TOOLS})


def wait_tickets(n, secs=10):
    end = time.time() + secs
    while time.time() < end and len(bq.tickets()) != n:
        time.sleep(0.05)
    return len(bq.tickets()) == n


log = os.path.join(TMP, "urutan.txt")
ps = []
for i, label in enumerate("ABCD"):
    ps.append(worker(label, log, 0.4))
    wait_tickets(i + 1)
codes = [p.wait(30) for p in ps]
lines = open(log).read().split("\n")[:-1]
t("empat proses: bergantian satu per satu (tidak pernah tumpang tindih), urut kedatangan", codes == [0] * 4 and lines == [f"{a} {x}" for x in "ABCD" for a in ("masuk", "keluar")], str(lines))
t("tiket dibersihkan setelah selesai", bq.tickets() == [] and os.listdir(bq.queue_dir()) == [])

p = worker("mati", os.path.join(TMP, "x"), 60)
wait_tickets(1)
time.sleep(0.3)
me = bq.Turn("saya")
told = []
t("batas tunggu: menyerah dan tiket sendiri dihapus", not me.acquire(0.6, told.append, poll=0.1) and told == ["mati"] and len(bq.tickets()) == 1, str((told, bq.tickets())))
p.send_signal(signal.SIGKILL)
p.wait()
me = bq.Turn("saya")
t("pemilik giliran mati mendadak: antrian tidak macet", me.acquire(3, poll=0.1) and len(bq.tickets()) == 1)
t("belum ada yang menunggu", not me.others_waiting())
w = worker("penunggu", os.path.join(TMP, "y"), 0.1)
wait_tickets(2)
t("others_waiting mendeteksi penunggu", me.others_waiting())
time.sleep(0.5)
t("penunggu belum jalan selama giliran dipegang", not os.path.exists(os.path.join(TMP, "y")))
me.release()
t("setelah dilepas penunggu jalan", w.wait(10) == 0 and os.path.exists(os.path.join(TMP, "y")))
os.environ["BROWSER_QUEUE"] = "0"
t("BROWSER_QUEUE=0 mematikan antrian", bq.Turn("x").acquire(0) and bq.tickets() == [])
os.environ.pop("BROWSER_QUEUE")

print("[Protokol crawler saat antrian penuh]")
holder = worker("pencarian lain", os.path.join(TMP, "z"), 60)
wait_tickets(1)
time.sleep(0.3)
env = {**os.environ, "BROWSER_QUEUE_WAIT": "1", "TIKTOK_DATA_DIR": TMP}
r = subprocess.run([sys.executable, os.path.join(TOOLS, "social_crawl.py"), "--comments", "--session-dir", TMP], input=json.dumps([{"id": 7, "url": "https://www.tiktok.com/@a/video/7437000000000000000"}]), capture_output=True, text=True, env=env, timeout=60)
out = [json.loads(x) for x in r.stdout.splitlines() if x.startswith("{")]
t("komentar: memberi tahu menunggu lalu 'deferred' (bukan gagal)", r.returncode == 0 and out[0].get("queue") == "wait" and out[0]["behind"] == "pencarian lain" and out[-1] == {**out[-1], "id": 7, "status": "deferred", "reason": "queue"}, r.stdout + r.stderr)
r = subprocess.run([sys.executable, os.path.join(TOOLS, "social_crawl.py"), "--session-dir", TMP], input=json.dumps({"session_dir": TMP, "jobs": [{"id": 1, "platform": "x", "term": "a"}]}), capture_output=True, text=True, env=env, timeout=60)
out = [json.loads(x) for x in r.stdout.splitlines() if x.startswith("{")]
t("pencarian: status queue_timeout per pencarian", r.returncode == 0 and out[-1]["status"] == "queue_timeout" and out[-1]["id"] == 1, r.stdout + r.stderr)
r = subprocess.run([sys.executable, os.path.join(TOOLS, "instagram_comments.py")], input=json.dumps([{"id": 3, "url": "https://www.instagram.com/p/AAA/"}]), capture_output=True, text=True, env=env, timeout=60)
out = [json.loads(x) for x in r.stdout.splitlines() if x.startswith("{")]
t("komentar Instagram ikut antrian", r.returncode in (0, 3) and (r.returncode == 3 or out[-1]["status"] == "deferred"), r.stdout + r.stderr)
holder.kill()
holder.wait()
r = subprocess.run([sys.executable, os.path.join(TOOLS, "social_crawl.py"), "--session-dir", TMP], input=json.dumps({"session_dir": TMP, "jobs": []}), capture_output=True, text=True, env=env, timeout=60)
t("antrian kosong: tidak ada baris antrian tambahan pada keluaran", r.returncode == 0 and '"queue"' not in r.stdout and bq.tickets() == [], r.stdout + r.stderr)

shutil.rmtree(TMP, ignore_errors=True)
print("SEMUA LULUS" if not fail else f"{fail} GAGAL")
sys.exit(1 if fail else 0)
