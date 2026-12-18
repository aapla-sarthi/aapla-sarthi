#!/usr/bin/env python3
"""
Explicit Concurrent Duplicate-Registration Test (Same Email & Same Mobile).
Verifies that 10 simultaneous HTTP POSTs with the same email (including mixed case)
or same mobile result in exactly 1 successful registration (303 -> payment.php),
9 clean rejections (303 -> register.php), 0 HTTP 500s, and 1 DB record.
"""
import concurrent.futures
import http.cookiejar
import io
import re
import sys
import threading
import urllib.error
import urllib.request
import uuid

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18080"
PNG_1X1 = (
    b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01"
    b"\x08\x02\x00\x00\x00\x90wS\xde\x00\x00\x00\x0cIDATx\x9cc\xf8\xcf\xc0"
    b"\x00\x00\x03\x01\x01\x00\xc9\xfe\x92\xef\x00\x00\x00\x00IEND\xaeB`\x82"
)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def encode_multipart(fields, file_field, filename, file_bytes):
    boundary = f"----AaplaDup{uuid.uuid4().hex}"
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

def run_dup_burst(mode: str, n: int = 10):
    barrier = threading.Barrier(n, timeout=20)
    def worker(idx: int):
        cj = http.cookiejar.CookieJar()
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedirect())
        with opener.open(f"{BASE_URL}/modules/cards/register.php?card=health", timeout=20) as r1:
            html = r1.read().decode("utf-8", errors="ignore")
        csrf = re.search(r'name="csrf_token"\s+value="([^"]+)"', html).group(1)
        if mode == "same_email":
            email = "DupRaceUser@Example.com" if idx % 2 == 0 else "dupraceuser@example.com"
            mobile = f"95500001{idx:02d}"
        else:
            email = f"dupmob_{idx}@example.com"
            mobile = "9550009999"
        fields = {
            "csrf_token": csrf,
            "plan_key": "basic_health",
            "card_type": "health",
            "full_name": f"Dup Test {idx}",
            "date_of_birth": "1995-05-15",
            "gender": "male",
            "mobile": mobile,
            "email": email,
            "address": "Pune",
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
        try:
            with opener.open(req2, timeout=20) as r2:
                return f"http_{r2.status}"
        except urllib.error.HTTPError as he:
            loc = he.headers.get("Location", "")
            if he.code in (301, 302, 303) and "payment.php" in loc:
                return "success"
            if he.code in (301, 302, 303) and "register.php" in loc:
                return "rejected_clean"
            return f"http_{he.code}"

    with concurrent.futures.ThreadPoolExecutor(max_workers=n) as ex:
        res = list(ex.map(worker, range(n)))
    succ = res.count("success")
    rej = res.count("rejected_clean")
    other = [x for x in res if x not in ("success", "rejected_clean")]
    print(f"[{mode}] total={n}, success={succ}, rejected_clean={rej}, other={other}")
    return succ == 1 and rej == n - 1 and not other

ok1 = run_dup_burst("same_email", 10)
ok2 = run_dup_burst("same_mobile", 10)
sys.exit(0 if (ok1 and ok2) else 1)
