"""Private stdin/stdout worker for local QR encoding and offline HTML printing."""
import sys
from pathlib import Path


def qr(payload):
    from reportlab.graphics.barcode.qrencoder import QRCode, QRErrorCorrectLevel

    code = QRCode(None, QRErrorCorrectLevel.M)
    code.addData(payload)
    code.make()
    n = code.getModuleCount()
    path = ''.join(f'M{x+4} {y+4}h1v1h-1z' for y in range(n)
                   for x in range(n) if code.isDark(y, x))
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {n+8} {n+8}" '
            f'shape-rendering="crispEdges"><rect width="100%" height="100%" fill="white"/>'
            f'<path d="{path}"/></svg>').encode()


def pdf(html):
    from playwright.sync_api import sync_playwright

    with sync_playwright() as driver:
        choices = [driver.chromium.executable_path,
                   'C:/Program Files/Google/Chrome/Application/chrome.exe',
                   'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe']
        exe = next(path for path in choices if Path(path).is_file())
        browser = driver.chromium.launch(executable_path=exe, timeout=10000)
        try:
            page = browser.new_page(java_script_enabled=False, service_workers='block')
            page.route('**/*', lambda route: route.abort())
            page.emulate_media(media='print')
            page.set_content(html, timeout=8000)
            return page.pdf(prefer_css_page_size=True, print_background=True)
        finally:
            browser.close()


if __name__ == '__main__':
    render = {'pdf': pdf, 'qr': qr}[sys.argv[1]]
    sys.stdout.buffer.write(render(sys.stdin.buffer.read().decode('utf-8')))
