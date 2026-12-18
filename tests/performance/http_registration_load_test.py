#!/usr/bin/env python3
"""
Real HTTP Registration POST Load Test against isolated Apache + PHP 8.3 + MySQL 8.0.
Executes full GET (session + CSRF token) -> POST multipart/form-data (with PNG photo)
to /modules/cards/process_registration.php, counting ONLY verified 302 redirects to
payment.php (never counting HTTP 200 error pages as completed registrations).
"""
import concurrent.futures
import http.cookiejar
import io
import os
import re
import sys
import time
import urllib.error
import urllib.request
import uuid

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18080"
LEVELS = [10, 25, 50, 100, 200, 300]

# Valid 1x1 PNG bytes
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

def run_one(run_tag: str, idx: int):
    t0 = time.perf_counter()
    cj = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(cj),
        NoRedirect(),
    )
    try:
        req1 = urllib.request.Request(f"{BASE_URL}/modules/cards/register.php?card=health")
        with opener.open(req1, timeout=20) as resp1:
            html = resp1.read().decode("utf-8", errors="ignore")
        m = re.search(r'name="csrf_token"\s+value="([^"]+)"', html)
        if not m:
            return False, (time.perf_counter() - t0) * 1000, "no_csrf_token"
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
        try:
            with opener.open(req2, timeout=25) as resp2:
                return False, (time.perf_counter() - t0) * 1000, f"http_{resp2.status}_no_redirect"
        except urllib.error.HTTPError as he:
            loc = he.headers.get("Location", "")
            if he.code in (301, 302, 303) and "payment.php" in loc:
                return True, (time.perf_counter() - t0) * 1000, "ok"
            return False, (time.perf_counter() - t0) * 1000, f"http_{he.code}_loc_{loc}"
    except Exception as ex:
        return False, (time.perf_counter() - t0) * 1000, str(ex)[:80]

print(f"Aapla Sarthi Real HTTP Registration POST Load Test -> {BASE_URL}")
print("| Concurrent | Success | Failed | Wall (s) | Avg (ms) | P95 (ms) | P99 (ms) | Throughput (reg/s) | Sample Failure |")
print("|---:|---:|---:|---:|---:|---:|---:|---:|---|")

for n in LEVELS:
    tag = f"{int(time.time()) % 100000}{n}"
    t_start = time.perf_counter()
    results = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=n) as ex:
        futs = [ex.submit(run_one, tag, i) for i in range(1, n + 1)]
        for f in concurrent.futures.as_completed(futs):
            results.append(f.result())
    wall = max(0.001, time.perf_counter() - t_start)
    ok = sum(1 for r in results if r[0])
    fail = len(results) - ok
    lats = sorted(r[1] for r in results)
    avg = sum(lats) / len(lats)
    p95 = lats[int(0.95 * (len(lats) - 1))]
    p99 = lats[int(0.99 * (len(lats) - 1))]
    err_sample = next((r[2] for r in results if not r[0]), "-")
    print(f"| {n} | {ok} | {fail} | {wall:.2f} | {avg:.1f} | {p95:.1f} | {p99:.1f} | {ok / wall:.2f} | {err_sample} |")
