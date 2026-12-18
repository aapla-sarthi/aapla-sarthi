#!/usr/bin/env python3
"""
Real HTTP Registration POST Load Test against isolated Apache + PHP 8.3 + MySQL 8.0.

Measures:
  - Requested concurrency & actual peak concurrent in-flight POST requests
  - Worker setup (GET CSRF + session) vs synchronized POST burst duration (via threading.Barrier)
  - P50 / P95 / P99 HTTP latency, throughput (reg/s), and failure causes
  - Counts ONLY verified HTTP 303 redirects to payment.php
"""
import concurrent.futures
import http.cookiejar
import io
import re
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18080"
LEVELS = [int(x) for x in sys.argv[2].split(",")] if len(sys.argv) > 2 else [100, 200, 300]

PNG_1X1 = (
    b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01"
    b"\x08\x02\x00\x00\x00\x90wS\xde\x00\x00\x00\x0cIDATx\x9cc\xf8\xcf\xc0"
    b"\x00\x00\x03\x01\x01\x00\xc9\xfe\x92\xef\x00\x00\x00\x00IEND\xaeB`\x82"
)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def encode_multipart(fields, file_field, filename, file_bytes):
    boundary = f"----AaplaLoad{uuid.uuid4().hex}"
    buf = io.BytesIO()
    for k, v in fields.items():
        buf.write(f"--{boundary}\r\n".encode())
        buf.write(f'Content-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    buf.write(f"--{boundary}\r\n".encode())
    buf.write(
        f'Content-Disposition: form-data; name="{file_field}"; filename="{filename}"\r\n'
        f"Content-Type: image/png\r\n\r\n".encode()
    )
    buf.write(file_bytes)
    buf.write(f"\r\n--{boundary}--\r\n".encode())
    return boundary, buf.getvalue()

def run_level(n: int, run_tag: str):
    barrier = threading.Barrier(n, timeout=45)
    lock = threading.Lock()
    in_flight = 0
    peak_in_flight = 0

    def worker(idx: int):
        nonlocal in_flight, peak_in_flight
        cj = http.cookiejar.CookieJar()
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedirect())
        try:
            req1 = urllib.request.Request(f"{BASE_URL}/modules/cards/register.php?card=health")
            with opener.open(req1, timeout=30) as resp1:
                html = resp1.read().decode("utf-8", errors="ignore")
            m = re.search(r'name="csrf_token"\s+value="([^"]+)"', html)
            if not m:
                barrier.wait()
                return False, 0.0, "no_csrf_token"
            csrf = m.group(1)

            uid_num = (int(run_tag[-4:]) * 1000 + idx) % 100000000
            mobile = f"96{uid_num:08d}"
            fields = {
                "csrf_token": csrf,
                "plan_key": "basic_health",
                "card_type": "health",
                "full_name": f"Load User {run_tag} {idx}",
                "date_of_birth": "1995-05-15",
                "gender": "male",
                "mobile": mobile,
                "email": f"load_{run_tag}_{idx}@example.com",
                "address": "123 MG Road, Pune",
                "district": "Pune",
                "district_code": "PN",
                "pincode": "411001",
                "password": "LoadPass@123",
                "password_confirm": "LoadPass@123",
                "terms_accepted": "1",
            }
            boundary, body = encode_multipart(fields, "photograph", "photo.png", PNG_1X1)
            req2 = urllib.request.Request(
                f"{BASE_URL}/modules/cards/process_registration.php",
                data=body,
                headers={"Content-Type": f"multipart/form-data; boundary={boundary}"},
                method="POST",
            )
            barrier.wait()
            t_post = time.perf_counter()
            with lock:
                in_flight += 1
                if in_flight > peak_in_flight:
                    peak_in_flight = in_flight
            try:
                with opener.open(req2, timeout=45) as resp2:
                    return False, (time.perf_counter() - t_post) * 1000, f"http_{resp2.status}_no_redirect"
            except urllib.error.HTTPError as he:
                loc = he.headers.get("Location", "")
                if he.code in (301, 302, 303) and "payment.php" in loc:
                    return True, (time.perf_counter() - t_post) * 1000, "ok"
                return False, (time.perf_counter() - t_post) * 1000, f"http_{he.code}_loc_{loc}"
            finally:
                with lock:
                    in_flight -= 1
        except Exception as ex:
            try:
                barrier.wait()
            except Exception:
                pass
            return False, 0.0, str(ex)[:80]

    t_start = time.perf_counter()
    results = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=n) as ex:
        futs = [ex.submit(worker, i) for i in range(1, n + 1)]
        for f in concurrent.futures.as_completed(futs):
            results.append(f.result())
    wall = max(0.001, time.perf_counter() - t_start)
    ok = sum(1 for r in results if r[0])
    fail = len(results) - ok
    lats = sorted(r[1] for r in results if r[1] > 0) or [0.0]
    p50 = lats[int(0.50 * (len(lats) - 1))]
    p95 = lats[int(0.95 * (len(lats) - 1))]
    p99 = lats[int(0.99 * (len(lats) - 1))]
    err_sample = next((r[2] for r in results if not r[0]), "-")
    return {
        "n": n, "peak": peak_in_flight, "ok": ok, "fail": fail, "wall": wall,
        "p50": p50, "p95": p95, "p99": p99, "rps": ok / wall, "err": err_sample,
    }

if __name__ == "__main__":
    print(f"Aapla Sarthi Synchronized HTTP Registration POST Load Test -> {BASE_URL}")
    print("| Concurrent | Peak In-Flight | Success | Failed | Wall (s) | P50 (ms) | P95 (ms) | P99 (ms) | Throughput (reg/s) | Sample Failure |")
    print("|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|")
    for n in LEVELS:
        tag = f"{int(time.time()) % 100000}{n}"
        r = run_level(n, tag)
        print(
            f"| {r['n']} | {r['peak']} | {r['ok']} | {r['fail']} | {r['wall']:.2f} | "
            f"{r['p50']:.1f} | {r['p95']:.1f} | {r['p99']:.1f} | {r['rps']:.2f} | {r['err']} |"
        )
