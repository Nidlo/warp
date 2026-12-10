#!/usr/bin/env bash
# Installs k6 + generates the body-scan fixture image.
# Idempotent - safe to re-run.

set -e

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${HERE}/.." && pwd)"
FIXTURE="${ROOT}/k6/fixtures/body-scan-sample.jpg"

# 1. Install k6 if missing
if command -v k6 >/dev/null 2>&1; then
    echo "✓ k6 already installed: $(k6 version | head -1)"
else
    echo "Installing k6..."
    if [[ "$OSTYPE" == "darwin"* ]]; then
        brew install k6
    elif [[ "$OSTYPE" == "linux-gnu"* ]]; then
        # Grafana's apt repo
        sudo gpg -k
        sudo gpg --no-default-keyring --keyring /usr/share/keyrings/k6-archive-keyring.gpg \
            --keyserver hkp://keyserver.ubuntu.com:80 --recv-keys C5AD17C747E3415A3642D57D77C6C491D6AC1D69
        echo "deb [signed-by=/usr/share/keyrings/k6-archive-keyring.gpg] https://dl.k6.io/deb stable main" | \
            sudo tee /etc/apt/sources.list.d/k6.list
        sudo apt-get update
        sudo apt-get install -y k6
    else
        echo "Unsupported OS: $OSTYPE - install k6 manually (https://k6.io/docs/get-started/installation/)" >&2
        exit 1
    fi
fi

# 2. Generate the body-scan fixture if missing.
#    A tiny valid JPEG. Fitscan rejects it as not-a-pose, but auth +
#    multipart parsing still get exercised, which is what we're testing.
mkdir -p "${ROOT}/k6/fixtures"
if [ ! -f "$FIXTURE" ]; then
    echo "Generating body-scan fixture image..."
    if command -v convert >/dev/null 2>&1; then
        # ImageMagick - produces a realistic-sized JPEG
        convert -size 200x200 xc:white -quality 80 "$FIXTURE"
    elif python3 -c "import PIL" 2>/dev/null; then
        python3 -c "from PIL import Image; Image.new('RGB', (200, 200), 'white').save('$FIXTURE', 'JPEG', quality=80)"
    else
        # Fallback - base64-decoded minimal valid 1x1 JPEG (~125 bytes)
        base64 -d > "$FIXTURE" <<'B64'
/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkz
ODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/2wBDARESEhgVGC8aGi9jQjhCY2NjY2Nj
Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2P/wAARCAABAAEDASIA
AhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQA
AAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3
ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWm
p6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEA
AwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSEx
BhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElK
U1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3
uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD/AD/6
KKKAP//Z
B64
    fi
fi

# 3. Verify the fixture parses as JPEG
file "$FIXTURE" | grep -qi 'jpeg' || {
    echo "⚠ Fixture $FIXTURE doesn't look like a JPEG; check the install above." >&2
    exit 1
}

echo "✓ k6 ready: $(k6 version | head -1)"
echo "✓ Fixture ready: $FIXTURE ($(wc -c < "$FIXTURE") bytes)"
