#!/usr/bin/env bash
# Pasang crawler TikTok (Pydoll + Google Chrome + Xvfb + VNC) di server Ubuntu/Debian. Jalankan sebagai root dari mana saja:
#   bash /home/mastio/htdocs/analisaas.iotomagz.com/deploy/install_tiktok.sh
# Bisa diubah: SITE_USER=mastio VENV=/opt/analisaas-venv bash install_tiktok.sh
set -euo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SITE_USER="${SITE_USER:-$(stat -c %U "$APP_DIR")}"
VENV="${VENV:-/opt/analisaas-venv}"
[ "$(id -u)" = 0 ] || { echo "Jalankan sebagai root."; exit 1; }
[ "$SITE_USER" != root ] || { echo "Pemilik folder situs adalah root. Isi SITE_USER=<user situs>."; exit 1; }
[ -x "$VENV/bin/python" ] || { echo "venv tidak ditemukan di $VENV. Isi VENV=<folder venv>."; exit 1; }
"$VENV/bin/python" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 10) else 1)' || { echo "Pydoll butuh Python 3.10 atau lebih baru."; exit 1; }

echo "== 1/4 Paket sistem: layar virtual & VNC"
apt-get update -qq
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq xvfb x11vnc novnc websockify fluxbox fonts-liberation fonts-noto-color-emoji wget ca-certificates

echo "== 2/4 Google Chrome"
if ! command -v google-chrome >/dev/null 2>&1; then
  [ "$(dpkg --print-architecture)" = amd64 ] || { echo "Google Chrome hanya tersedia untuk amd64."; exit 1; }
  tmp="$(mktemp -d)"; chmod 755 "$tmp"
  wget -q -O "$tmp/chrome.deb" https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$tmp/chrome.deb"
  rm -rf "$tmp"
fi
google-chrome --version

echo "== 3/4 Pydoll di $VENV"
"$VENV/bin/pip" install -q -r "$APP_DIR/tools/requirements.txt"

echo "== 4/4 Layanan systemd (berjalan sebagai $SITE_USER)"
install -d -o "$SITE_USER" -g "$(id -gn "$SITE_USER")" "$APP_DIR/data"
sed -e "s|@APP_DIR@|$APP_DIR|g" -e "s|@USER@|$SITE_USER|g" -e "s|@VENV@|$VENV|g" "$APP_DIR/deploy/analisaas-tiktok.service" > /etc/systemd/system/analisaas-tiktok.service
systemctl daemon-reload
systemctl enable analisaas-tiktok.service
systemctl restart analisaas-tiktok.service
sleep 8
systemctl --no-pager --lines=15 status analisaas-tiktok.service || true
sudo -u "$SITE_USER" -H "$VENV/bin/python" "$APP_DIR/tools/tiktok_pydoll.py" check || true

cat <<MSG

Selesai. Langkah berikutnya:
  1. Pastikan .env berisi: COMMENTS_PYTHON=$VENV/bin/python
  2. Kata sandi VNC:   cat $APP_DIR/data/tiktok_vnc.pass
  3. Di komputer Anda: ssh -L 6099:127.0.0.1:6099 root@<IP server>
     lalu buka:        http://127.0.0.1:6099/vnc.html
  4. Di layar VNC: login akun TikTok KHUSUS (lewati bila sudah mengunggah data/social_session/tiktok.json)
  5. Uji dan tandai siap:
     sudo -u $SITE_USER -H $VENV/bin/python $APP_DIR/tools/tiktok_pydoll.py login-check
  6. Popup "Layar VNC" di dashboard (administrator utama): tempel $APP_DIR/deploy/nginx-tiktok-vnc.conf
     ke Vhost situs di CloudPanel. Setelah itu langkah 3 tidak diperlukan lagi.
MSG
