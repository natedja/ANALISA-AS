"""Ubah GeoJSON 38 provinsi -> app/static/provinces.json (path SVG ringan, siap pakai).
Jalankan ulang bila ingin mengganti sumber peta:  python tools/build_map.py"""
import json, math, pathlib
ROOT = pathlib.Path(__file__).resolve().parent.parent
LON0, LON1, LAT0, LAT1, W = 94.3, 141.7, 6.5, -11.5, 1000
K = W / (LON1 - LON0)
H = round((LAT0 - LAT1) * K)
RENAME = {"Daerah Istimewa Yogyakarta": "DI Yogyakarta"}
EPS = 0.12  # toleransi penyederhanaan (px)

def proj(lon, lat): return ((lon - LON0) * K, (LAT0 - lat) * K)

def dp(pts, eps):
    if len(pts) < 3: return pts
    (x1, y1), (x2, y2) = pts[0], pts[-1]
    dx, dy = x2 - x1, y2 - y1; n = math.hypot(dx, dy) or 1e-9
    idx, dmax = 0, 0
    for i in range(1, len(pts) - 1):
        d = abs(dy * pts[i][0] - dx * pts[i][1] + x2 * y1 - y2 * x1) / n
        if d > dmax: idx, dmax = i, d
    if dmax > eps: return dp(pts[:idx + 1], eps)[:-1] + dp(pts[idx:], eps)
    return [pts[0], pts[-1]]

def simplify_ring(r, eps):
    # cincin tertutup: titik awal == titik akhir membuat garis degenerate, jadi belah di titik terjauh dulu
    k = max(range(len(r)), key=lambda i: (r[i][0] - r[0][0]) ** 2 + (r[i][1] - r[0][1]) ** 2)
    return dp(r[:k + 1], eps)[:-1] + dp(r[k:], eps)

def area(r): return abs(sum(r[i][0] * r[i + 1][1] - r[i + 1][0] * r[i][1] for i in range(len(r) - 1))) / 2

raw = json.load(open(ROOT / "tools/geo38_raw.json"))
out = []
for f in raw["features"]:
    name = RENAME.get(f["properties"]["PROVINSI"], f["properties"]["PROVINSI"])
    g = f["geometry"]
    polys = g["coordinates"] if g["type"] == "MultiPolygon" else [g["coordinates"]]
    rings = [[proj(*p[:2]) for p in poly[0]] for poly in polys]
    big = max(rings, key=area)
    d, xs, ys = [], [], []
    for r in rings:
        if r is not big and area(r) < 1.2: continue
        s = simplify_ring(r, EPS)
        if len(s) < 4: continue
        d.append("M" + "L".join(f"{x:.1f} {y:.1f}" for x, y in s) + "Z")
        xs += [p[0] for p in s]; ys += [p[1] for p in s]
    cx, cy = sum(p[0] for p in big) / len(big), sum(p[1] for p in big) / len(big)
    out.append({"name": name, "d": "".join(d), "cx": round(cx, 1), "cy": round(cy, 1),
                "small": (max(xs) - min(xs)) < 14 and (max(ys) - min(ys)) < 14})
json.dump({"w": W, "h": H, "provinces": out}, open(ROOT / "app/static/provinces.json", "w"), separators=(",", ":"))
print(len(out), "provinsi,", (ROOT / "app/static/provinces.json").stat().st_size // 1024, "KB, viewBox", W, H)
