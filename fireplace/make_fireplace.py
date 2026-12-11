"""Pixel-art Christmas fireplace — seamless loop video + crackling fire audio.

Usage:
    python3 make_fireplace.py            # renders loop (10 s) + WAV + 10-min version
    python3 make_fireplace.py --still    # renders one PNG frame for preview

Everything that moves is periodic in the loop length, so the last frame flows
straight into the first one (video and audio both).
"""
import math
import subprocess
import sys
from pathlib import Path

import numpy as np
from PIL import Image, ImageDraw

OUT = Path(__file__).resolve().parent / "out"
W, H = 480, 270          # pixel-art canvas (scaled x4 -> 1920x1080)
SCALE = 4
FPS = 30
SEC = 10                 # loop length, seconds
N = FPS * SEC
SR = 48000               # audio sample rate
LONG_MIN = 10            # length of the long YouTube version, minutes

rng = np.random.default_rng(2026)

# --------------------------------------------------------------------------
# helpers
# --------------------------------------------------------------------------
BAYER4 = (np.array([[0, 8, 2, 10], [12, 4, 14, 6], [3, 11, 1, 9], [15, 7, 13, 5]]) + 0.5) / 16.0
BAYER = np.tile(BAYER4, (H // 4 + 1, W // 4 + 1))[:H, :W]


def rect(d, x0, y0, x1, y1, c):
    d.rectangle([x0, y0, x1 - 1, y1 - 1], fill=c)


def shade(c, k):
    return tuple(int(max(0, min(255, v * k))) for v in c)


def make_noise_table(h, w, seed):
    return np.random.default_rng(seed).random((h, w))


def sample_noise(tab, u, v):
    """Bilinear value noise, wrapping in both directions (tileable)."""
    th, tw = tab.shape
    iu = np.floor(u).astype(int)
    iv = np.floor(v).astype(int)
    fu = u - iu
    fv = v - iv
    fu = fu * fu * (3 - 2 * fu)
    fv = fv * fv * (3 - 2 * fv)
    u0, u1 = iu % tw, (iu + 1) % tw
    v0, v1 = iv % th, (iv + 1) % th
    a = tab[v0, u0] * (1 - fu) + tab[v0, u1] * fu
    b = tab[v1, u0] * (1 - fu) + tab[v1, u1] * fu
    return a * (1 - fv) + b * fv


# --------------------------------------------------------------------------
# static scene
# --------------------------------------------------------------------------
FIRE_X0, FIRE_X1 = 192, 288      # firebox opening
FIRE_Y0, FIRE_Y1 = 134, 214
FIRE_CX = 240
FLOOR_Y = 222


def build_scene():
    img = Image.new("RGB", (W, H))
    d = ImageDraw.Draw(img)
    lit = np.ones((H, W), np.float32)          # 1 = lit by room light, 0 = self-lit

    # ---- wallpaper
    rect(d, 0, 0, W, FLOOR_Y, (66, 24, 32))
    for x in range(0, W, 16):
        rect(d, x + 4, 0, x + 10, 176, (76, 29, 37))
        rect(d, x + 6, 0, x + 8, 176, (84, 34, 40))
    for y in range(6, 172, 16):
        for x in range(0, W, 16):
            ox = 8 if (y // 16) % 2 else 0
            cx = x + ox + 15
            d.point([(cx, y), (cx - 1, y + 1), (cx + 1, y + 1), (cx, y + 2)], fill=(116, 70, 44))
    # ---- wainscoting
    rect(d, 0, 172, W, 176, (96, 58, 32))
    rect(d, 0, 176, W, FLOOR_Y, (62, 36, 22))
    for x in range(4, W, 40):
        rect(d, x, 182, x + 34, 214, (70, 41, 25))
        rect(d, x, 182, x + 34, 183, (52, 30, 18))
        rect(d, x, 213, x + 34, 214, (84, 50, 30))
    rect(d, 0, 216, W, FLOOR_Y, (44, 25, 15))

    # ---- floor planks
    for row, y in enumerate(range(FLOOR_Y, H, 7)):
        x = -((row * 37) % 90)
        while x < W:
            ln = int(rng.integers(60, 120))
            base = np.array([98, 60, 34]) * rng.uniform(0.85, 1.1)
            rect(d, x, y, x + ln, y + 6, tuple(base.astype(int)))
            rect(d, x, y, x + ln, y + 1, tuple((base * 1.12).clip(0, 255).astype(int)))
            rect(d, x + ln - 1, y, x + ln, y + 6, (52, 30, 18))
            x += ln
        rect(d, 0, y + 6, W, y + 7, (54, 31, 18))

    # ---- rug
    rx0, rx1, ry0, ry1 = 156, 324, 236, 264
    rect(d, rx0 + 3, ry0, rx1 - 3, ry1, (120, 26, 30))
    rect(d, rx0, ry0 + 3, rx1, ry1 - 3, (120, 26, 30))
    rect(d, rx0 + 1, ry0 + 1, rx1 - 1, ry1 - 1, (120, 26, 30))
    rect(d, rx0 + 6, ry0 + 4, rx1 - 6, ry0 + 5, (206, 160, 80))
    rect(d, rx0 + 6, ry1 - 5, rx1 - 6, ry1 - 4, (206, 160, 80))
    rect(d, rx0 + 4, ry0 + 6, rx0 + 5, ry1 - 6, (206, 160, 80))
    rect(d, rx1 - 5, ry0 + 6, rx1 - 4, ry1 - 6, (206, 160, 80))
    for x in range(rx0 + 12, rx1 - 10, 12):
        d.point([(x, 250), (x - 1, 249), (x + 1, 249), (x - 1, 251), (x + 1, 251)], fill=(40, 90, 60))
        d.point([(x + 6, 244), (x + 6, 256)], fill=(220, 200, 150))
    for x in range(rx0 + 4, rx1 - 4, 3):
        d.point([(x, ry0 - 1), (x, ry1)], fill=(220, 200, 150))

    # ---- fireplace body (bricks)
    bx0, bx1, by0, by1 = 160, 320, 98, 220
    rect(d, bx0, by0, bx1, by1, (58, 38, 34))
    for r, y in enumerate(range(by0, by1, 6)):
        off = 0 if r % 2 == 0 else 7
        for x in range(bx0 - off, bx1, 14):
            c = np.array([128, 54, 40]) * rng.uniform(0.82, 1.12)
            xa, xb = max(x + 1, bx0), min(x + 14, bx1)
            if xb > xa:
                rect(d, xa, y + 1, xb, y + 6, tuple(c.clip(0, 255).astype(int)))
                rect(d, xa, y + 1, xb, y + 2, tuple((c * 1.15).clip(0, 255).astype(int)))
    # side pillars shading
    rect(d, bx0, by0, bx0 + 2, by1, (70, 30, 24))
    rect(d, bx1 - 2, by0, bx1, by1, (50, 22, 18))

    # firebox: stone surround + arch opening
    rect(d, FIRE_X0 - 8, FIRE_Y0 - 10, FIRE_X1 + 8, FIRE_Y1 + 4, (96, 86, 80))
    for y in range(FIRE_Y0 - 10, FIRE_Y1 + 4, 5):
        rect(d, FIRE_X0 - 8, y, FIRE_X1 + 8, y + 1, (78, 70, 66))
    # opening with stepped arch
    opening = np.zeros((H, W), bool)
    steps = [(0, 20), (2, 12), (4, 7), (6, 4), (8, 2), (10, 0)]
    for dy, inset in steps:
        y = FIRE_Y0 - 10 + dy + 4
        opening[y:y + 2, FIRE_X0 + inset:FIRE_X1 - inset] = True
    opening[FIRE_Y0 + 4:FIRE_Y1, FIRE_X0:FIRE_X1] = True
    arr = np.array(img)
    # back wall of firebox: dark sooty bricks
    yy, xx = np.mgrid[0:H, 0:W]
    back = np.where(((yy // 5 + (xx // 10 + (yy // 5) % 2)) % 2 == 0)[..., None],
                    np.array([30, 16, 14]), np.array([24, 12, 11]))
    mortar = (yy % 5 == 0) | ((xx + ((yy // 5) % 2) * 5) % 10 == 0)
    back = np.where(mortar[..., None], np.array([14, 8, 8]), back)
    arr[opening] = back[opening]
    img = Image.fromarray(arr.astype(np.uint8))
    d = ImageDraw.Draw(img)

    # hearth
    rect(d, 172, 214, 308, 224, (104, 98, 92))
    rect(d, 172, 214, 308, 215, (132, 126, 118))
    rect(d, 172, 223, 308, 224, (60, 56, 52))
    # iron grate
    for x in range(200, 282, 8):
        rect(d, x, 206, x + 2, 214, (34, 30, 30))
    rect(d, 198, 210, 284, 212, (40, 36, 36))

    # ---- mantel
    rect(d, 148, 88, 332, 98, (112, 64, 34))
    rect(d, 148, 88, 332, 90, (146, 88, 50))
    rect(d, 148, 97, 332, 98, (60, 34, 18))
    rect(d, 152, 98, 328, 100, (40, 22, 14))

    # ---- window + curtains
    wx0, wx1, wy0, wy1 = 30, 116, 34, 148
    for y in range(wy0, wy1):
        t = (y - wy0) / (wy1 - wy0)
        c = (int(10 + 20 * t), int(14 + 26 * t), int(36 + 46 * t))
        rect(d, wx0, y, wx1, y + 1, c)
    lit[wy0:wy1, wx0:wx1] = 0.0
    # stars
    for _ in range(30):
        sx, sy = int(rng.integers(wx0, wx1)), int(rng.integers(wy0, wy0 + 70))
        d.point((sx, sy), fill=(150, 160, 200))
    # moon
    d.ellipse([92, 44, 104, 56], fill=(238, 232, 200))
    d.ellipse([96, 42, 108, 54], fill=(14, 18, 42))
    # snowy hills + pines
    for x in range(wx0, wx1):
        h1 = 128 + int(6 * math.sin(x * 0.08) + 3 * math.sin(x * 0.21))
        rect(d, x, h1, x + 1, wy1, (190, 200, 226))
        rect(d, x, h1, x + 1, h1 + 1, (226, 232, 246))
    for px, ph in [(42, 22), (58, 16), (78, 26), (100, 18)]:
        base = 132
        for i in range(ph):
            w = 1 + i // 3
            rect(d, px - w, base - ph + i, px + w + 1, base - ph + i + 1, (18, 40, 40))
            if i % 4 == 0:
                rect(d, px - w, base - ph + i, px + w + 1, base - ph + i + 1, (200, 210, 230))
    # frame
    rect(d, wx0 - 4, wy0 - 4, wx1 + 4, wy0, (104, 62, 36))
    rect(d, wx0 - 4, wy1, wx1 + 4, wy1 + 4, (104, 62, 36))
    rect(d, wx0 - 4, wy0, wx0, wy1, (104, 62, 36))
    rect(d, wx1, wy0, wx1 + 4, wy1, (104, 62, 36))
    mx, my = (wx0 + wx1) // 2, (wy0 + wy1) // 2
    rect(d, mx - 2, wy0, mx + 2, wy1, (104, 62, 36))
    rect(d, wx0, my - 2, wx1, my + 2, (104, 62, 36))
    lit[wy0 - 4:wy1 + 4, wx0 - 4:wx0] = 1
    lit[wy0 - 4:wy1 + 4, wx1:wx1 + 4] = 1
    lit[wy0:wy1, mx - 2:mx + 2] = 1
    lit[my - 2:my + 2, wx0:wx1] = 1
    # snow on sill and pane corners
    rect(d, wx0 - 8, wy1 + 4, wx1 + 8, wy1 + 8, (126, 78, 44))
    rect(d, wx0 - 8, wy1 + 4, wx1 + 8, wy1 + 5, (156, 100, 60))
    for (x0, x1) in [(wx0, mx - 2), (mx + 2, wx1)]:
        for y0 in [my - 2, wy1]:
            for i in range(x1 - x0):
                hh = 2 + (i * 7 % 3 == 0)
                rect(d, x0 + i, y0 - hh, x0 + i + 1, y0, (236, 240, 250))
    # curtains
    for cx0, cx1 in [(14, 34), (112, 132)]:
        rect(d, cx0, 22, cx1, 168, (150, 30, 36))
        for x in range(cx0 + 2, cx1, 5):
            rect(d, x, 22, x + 2, 168, (120, 22, 28))
            rect(d, x + 2, 22, x + 3, 168, (176, 46, 50))
        rect(d, cx0, 104, cx1, 108, (212, 168, 80))
    rect(d, 8, 18, 138, 22, (90, 60, 40))
    d.ellipse([6, 16, 12, 23], fill=(212, 168, 80))
    d.ellipse([134, 16, 140, 23], fill=(212, 168, 80))

    # ---- firewood stack (left)
    for row in range(3):
        n_logs = 4 - row
        for i in range(n_logs):
            cx = 70 + i * 12 + row * 6
            cy = 214 - row * 10
            d.ellipse([cx - 6, cy - 5, cx + 6, cy + 5], fill=(92, 58, 34))
            d.ellipse([cx - 4, cy - 3, cx + 4, cy + 3], fill=(176, 130, 82))
            d.ellipse([cx - 2, cy - 1, cx + 2, cy + 1], fill=(140, 98, 58))
            d.point((cx, cy), fill=(110, 72, 40))
    # basket under it
    rect(d, 58, 212, 122, 222, (110, 76, 40))
    for x in range(58, 122, 4):
        rect(d, x, 212, x + 2, 222, (130, 92, 50))
    rect(d, 58, 212, 122, 213, (150, 110, 64))

    # ---- christmas tree (right)
    tree_mask = np.zeros((H, W), bool)
    tcx = 404
    tiers = [(40, 72, 14), (60, 98, 22), (82, 128, 30), (108, 160, 40), (136, 196, 50)]
    tree_img = Image.new("L", (W, H), 0)
    td = ImageDraw.Draw(tree_img)
    for top, bot, half in tiers:
        td.polygon([(tcx, top), (tcx - half, bot), (tcx + half, bot)], fill=255)
        # jagged bottom edge
        for x in range(tcx - half, tcx + half, 6):
            td.polygon([(x, bot), (x + 3, bot + 4), (x + 6, bot)], fill=255)
    tree_mask = np.array(tree_img) > 0
    # trunk + pot
    rect(d, tcx - 5, 198, tcx + 5, 208, (84, 52, 30))
    rect(d, tcx - 14, 206, tcx + 14, 220, (160, 34, 36))
    rect(d, tcx - 16, 204, tcx + 16, 208, (186, 46, 46))
    rect(d, tcx - 14, 212, tcx + 14, 214, (212, 168, 80))
    arr = np.array(img).astype(np.float32)
    g = np.array([26, 78, 44], np.float32)
    tex = rng.random((H, W))
    col = np.where((tex > 0.82)[..., None], g * 1.45, np.where((tex < 0.16)[..., None], g * 0.7, g))
    # light from left (fire side), shadow on right
    side = np.clip((xx - tcx) / 50.0, -1, 1)[..., None]
    col = col * (1.0 - 0.28 * side)
    arr[tree_mask] = col[tree_mask]
    img = Image.fromarray(arr.clip(0, 255).astype(np.uint8))
    d = ImageDraw.Draw(img)
    # garland / tinsel arcs on tree
    for top, bot, half in tiers[1:]:
        for x in range(tcx - half + 6, tcx + half - 6):
            y = int(bot - 8 - 4 * math.sin((x - tcx + half) / (2 * half) * math.pi))
            if tree_mask[y, x]:
                d.point((x, y), fill=(214, 178, 84))
    # ornaments (static baubles)
    tree_pts = np.argwhere(tree_mask)
    orn_cols = [(200, 30, 40), (220, 180, 70), (60, 110, 200), (220, 220, 230), (170, 60, 170)]
    for i in range(22):
        y, x = tree_pts[rng.integers(len(tree_pts))]
        if y < 50:
            continue
        c = orn_cols[i % len(orn_cols)]
        rect(d, x - 1, y - 1, x + 2, y + 2, c)
        d.point((x - 1, y - 1), fill=shade(c, 1.4))
        d.point((x, y - 2), fill=(200, 200, 200))

    # gifts under tree
    gifts = [(360, 204, 22, 16, (180, 36, 44), (230, 200, 90)),
             (384, 210, 16, 11, (40, 110, 70), (230, 230, 230)),
             (430, 200, 24, 20, (50, 80, 170), (230, 200, 90)),
             (454, 210, 18, 11, (220, 210, 190), (190, 40, 50)),
             (418, 212, 14, 9, (190, 140, 50), (180, 30, 40))]
    for gx, gy, gw, gh, gc, rc in gifts:
        rect(d, gx, gy, gx + gw, gy + gh, gc)
        rect(d, gx, gy, gx + gw, gy + 2, shade(gc, 1.25))
        rect(d, gx + gw // 2 - 1, gy, gx + gw // 2 + 1, gy + gh, rc)
        rect(d, gx, gy + gh // 2 - 1, gx + gw, gy + gh // 2 + 1, rc)
        d.point([(gx + gw // 2 - 3, gy - 2), (gx + gw // 2 - 2, gy - 1), (gx + gw // 2 + 2, gy - 2),
                 (gx + gw // 2 + 1, gy - 1), (gx + gw // 2 - 3, gy - 1), (gx + gw // 2 + 2, gy - 1)], fill=rc)

    # ---- wreath above fireplace
    wcx, wcy = 240, 52
    for a in range(0, 360, 4):
        for rr in (13, 16, 19):
            x = int(wcx + rr * math.cos(math.radians(a)))
            y = int(wcy + rr * math.sin(math.radians(a)))
            c = (30, 92, 48) if (a // 4 + rr) % 3 else (46, 120, 60)
            rect(d, x - 1, y - 1, x + 2, y + 2, c)
    for a in range(0, 360, 40):
        x = int(wcx + 16 * math.cos(math.radians(a + 20)))
        y = int(wcy + 16 * math.sin(math.radians(a + 20)))
        rect(d, x, y, x + 2, y + 2, (196, 28, 36))
    # bow
    bow = (200, 30, 40)
    d.polygon([(wcx, wcy + 17), (wcx - 9, wcy + 12), (wcx - 9, wcy + 22)], fill=bow)
    d.polygon([(wcx, wcy + 17), (wcx + 9, wcy + 12), (wcx + 9, wcy + 22)], fill=bow)
    rect(d, wcx - 2, wcy + 15, wcx + 3, wcy + 20, (230, 50, 56))
    d.polygon([(wcx - 1, wcy + 19), (wcx - 6, wcy + 31), (wcx - 2, wcy + 30)], fill=bow)
    d.polygon([(wcx + 1, wcy + 19), (wcx + 6, wcy + 31), (wcx + 2, wcy + 30)], fill=bow)

    # ---- mantel decor: candles, little houses
    for cx in (158, 322):
        rect(d, cx - 3, 70, cx + 3, 88, (236, 226, 204))
        rect(d, cx - 3, 70, cx - 1, 88, (250, 244, 228))
        rect(d, cx - 5, 86, cx + 5, 88, (212, 168, 80))
        rect(d, cx, 67, cx + 1, 70, (40, 30, 20))
    for hx, hc in [(186, (150, 40, 40)), (280, (60, 90, 140))]:
        rect(d, hx, 78, hx + 14, 88, hc)
        d.polygon([(hx - 2, 78), (hx + 7, 70), (hx + 16, 78)], fill=(236, 240, 250))
        rect(d, hx + 5, 82, hx + 9, 88, (60, 30, 20))
    # little nutcracker-ish figure? keep simple: pine sprigs on mantel
    for x in range(150, 332, 3):
        y = 86 + (x * 7) % 3
        d.point((x, y), fill=(36, 100, 52))

    # ---- stockings
    stockings = [(178, (180, 30, 38)), (222, (36, 110, 56)), (266, (180, 30, 38)), (302, (36, 110, 56))]
    for sx, sc in stockings:
        rect(d, sx + 1, 98, sx + 2, 101, (212, 168, 80))
        rect(d, sx - 4, 106, sx + 5, 124, sc)
        rect(d, sx - 4, 118, sx + 11, 126, sc)
        rect(d, sx + 9, 120, sx + 12, 125, sc)
        rect(d, sx - 3, 126, sx + 10, 127, shade(sc, 0.7))
        # stripes
        for y in range(110, 124, 5):
            rect(d, sx - 4, y, sx + 5, y + 1, (234, 230, 222))
        rect(d, sx - 5, 101, sx + 6, 107, (238, 236, 230))
        rect(d, sx - 5, 106, sx + 6, 107, (200, 200, 196))
        rect(d, sx + 7, 118, sx + 12, 120, (238, 236, 230))

    # garland along mantel front (swags)
    garland_pts = []
    for x in range(148, 332):
        seg = (x - 148) % 46
        y = 99 + int(5 * math.sin(seg / 46 * math.pi))
        garland_pts.append((x, y))
        rect(d, x, y - 1, x + 1, y + 2, (34, 96, 50) if x % 3 else (48, 122, 64))
    bg = np.array(img).astype(np.float32)
    return bg, lit, opening, tree_mask, garland_pts


# --------------------------------------------------------------------------
# logs (drawn on top of the fire)
# --------------------------------------------------------------------------
def build_logs():
    img = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    d = ImageDraw.Draw(img)
    bark = (70, 44, 28, 255)
    d.polygon([(204, 206), (272, 198), (276, 206), (208, 214)], fill=bark)
    d.polygon([(214, 200), (280, 208), (278, 214), (210, 208)], fill=(78, 50, 30, 255))
    d.ellipse([200, 205, 210, 215], fill=(168, 118, 72, 255))
    d.ellipse([202, 207, 208, 213], fill=(126, 86, 52, 255))
    d.ellipse([274, 205, 284, 215], fill=(168, 118, 72, 255))
    d.ellipse([276, 207, 282, 213], fill=(126, 86, 52, 255))
    d.polygon([(226, 196), (256, 194), (258, 200), (228, 202)], fill=(64, 40, 26, 255))
    arr = np.array(img).astype(np.float32)
    alpha = arr[..., 3] > 0
    # glowing ember cracks
    ember = np.zeros((H, W), np.float32)
    pts = np.argwhere(alpha)
    for k in range(70):
        y, x = pts[rng.integers(len(pts))]
        ember[y, x] = rng.uniform(0.3, 1.0)
    return arr[..., :3], alpha, ember


# --------------------------------------------------------------------------
# animated layers
# --------------------------------------------------------------------------
FIRE_PAL = np.array([
    [0, 0, 0],
    [96, 18, 10],
    [168, 36, 12],
    [222, 76, 16],
    [248, 134, 28],
    [255, 196, 64],
    [255, 238, 170],
], np.float32)
FIRE_TH = np.array([0.14, 0.26, 0.40, 0.55, 0.70, 0.86])

NT1 = make_noise_table(12, 32, 1)   # big shapes
NT2 = make_noise_table(24, 64, 2)   # detail
NT3 = make_noise_table(16, 48, 3)


def fire_field(tau):
    """Heat field in the firebox for loop phase tau in [0,1)."""
    ys, xs = np.mgrid[FIRE_Y0 - 10:FIRE_Y1, FIRE_X0:FIRE_X1].astype(np.float32)
    sway = 1.6 * np.sin(2 * np.pi * (2 * tau) + ys * 0.09) + 1.0 * np.sin(2 * np.pi * (3 * tau) + ys * 0.15 + 1.3)
    xw = xs + sway
    n1 = sample_noise(NT1, xw / 9.0, ys / 9.0 + tau * 12 * 5)
    n2 = sample_noise(NT2, xw / 4.5, ys / 4.5 + tau * 24 * 6)
    n3 = sample_noise(NT3, xw / 6.0 + 10, ys / 6.0 + tau * 16 * 4)
    n = 0.5 * n1 + 0.3 * n2 + 0.2 * n3
    xr = (xs - FIRE_CX) / 46.0
    yb = (FIRE_Y1 - ys) / 78.0
    # several flame tongues: centre tallest
    tongue = 0.75 + 0.25 * np.cos(xr * 3.2 * np.pi) * np.exp(-xr * xr * 2)
    xshape = np.clip(1 - xr * xr, 0, 1) ** 0.6
    heat = xshape * (1.25 - yb * 1.45 / tongue) + (n - 0.5) * 1.15
    heat += 0.12 * np.clip(1 - yb * 4, 0, 1)  # hot bed of coals
    heat -= 0.6 * np.clip(yb - 0.7, 0, 1)      # no detached blobs near the top
    return heat


def fire_rgb(heat):
    idx = np.searchsorted(FIRE_TH, heat)
    return FIRE_PAL[idx], idx > 0


def flicker(tau):
    return (1.0 + 0.07 * math.sin(2 * math.pi * 9 * tau + 0.4)
            + 0.05 * math.sin(2 * math.pi * 17 * tau + 2.1)
            + 0.035 * math.sin(2 * math.pi * 29 * tau + 4.0)
            + 0.03 * math.sin(2 * math.pi * 4 * tau + 1.0))


def main(still=False):
    OUT.mkdir(exist_ok=True)
    bg, lit, opening, tree_mask, garland_pts = build_scene()
    log_rgb, log_a, log_ember = build_logs()

    yy, xx = np.mgrid[0:H, 0:W].astype(np.float32)
    dist = np.sqrt(((xx - FIRE_CX) * 1.0) ** 2 + ((yy - 190) * 1.25) ** 2)
    falloff = np.exp(-dist / 110.0)
    amb = np.array([0.40, 0.36, 0.46], np.float32)
    warm = np.array([1.05, 0.70, 0.42], np.float32)

    # blinking lights: tree, garland, wreath
    lights = []
    cols = [(255, 70, 70), (255, 210, 80), (90, 200, 255), (110, 255, 130), (255, 120, 220)]
    tpts = np.argwhere(tree_mask)
    for i in range(46):
        y, x = tpts[rng.integers(len(tpts))]
        lights.append((x, y, cols[i % 5], int(rng.integers(1, 5)), rng.random()))
    for i, (x, y) in enumerate(garland_pts[4::10]):
        lights.append((x, y + 1, cols[i % 5], 2 + i % 3, (i * 0.37) % 1))
    for a in range(0, 360, 30):
        x = int(240 + 16 * math.cos(math.radians(a)))
        y = int(52 + 16 * math.sin(math.radians(a)))
        lights.append((x, y, (255, 214, 110), 3, a / 360))

    sparks = [(FIRE_CX + rng.normal(0, 16), rng.random(), int(rng.integers(1, 4)), rng.uniform(50, 80))
              for _ in range(28)]
    flakes = [(rng.uniform(30, 116), rng.random(), int(rng.integers(1, 4)), rng.random(), int(rng.integers(1, 3)))
              for _ in range(70)]
    candle_state = rng.integers(0, 3, size=(N // 3, 2))

    def render(f):
        tau = f / N
        I = flicker(tau)
        glow = np.clip(falloff * 1.15 * I, 0, 1.2)
        q = np.floor(glow * 7 + BAYER) / 7.0               # pixel-art banded light
        L = amb + q[..., None] * warm
        L = lit[..., None] * L + (1 - lit[..., None])
        frame = bg * L

        # fire
        heat = fire_field(tau)
        rgb, m = fire_rgb(heat)
        sub_open = opening[FIRE_Y0 - 10:FIRE_Y1, FIRE_X0:FIRE_X1]
        m &= sub_open
        region = frame[FIRE_Y0 - 10:FIRE_Y1, FIRE_X0:FIRE_X1]
        region[m] = rgb[m]

        # logs on top, lit by fire + pulsing embers
        frame[log_a] = log_rgb[log_a] * (L[log_a] * 0.9 + 0.25)
        pulse = 0.55 + 0.45 * np.sin(2 * np.pi * (3 * tau) + xx * 0.7 + yy * 1.3)
        e = (log_ember * pulse)[..., None]
        emb = log_ember > 0
        frame[emb] = (frame * (1 - e) + np.array([255, 120, 30]) * e)[emb]

        # sparks
        for x0, ph, c, top in sparks:
            s = (tau * c + ph) % 1.0
            if s > 0.6:
                continue
            y = int(206 - s / 0.6 * top)
            x = int(x0 + 4 * math.sin(2 * math.pi * (s * 2 + ph)))
            if 0 <= y < H and 0 <= x < W and opening[y, x]:
                b = 1 - s / 0.6
                frame[y, x] = np.array([255, 200, 90]) * (0.5 + 0.5 * b)

        # snow in the window
        for x0, ph, k, ph2, sz in flakes:
            s = (tau * k + ph) % 1.0
            y = int(34 + s * 114)
            x = int(x0 + 2.5 * math.sin(2 * math.pi * (tau * 2 + ph2) + s * 6))
            for dy in range(sz):
                for dx in range(sz):
                    yy_, xx_ = y + dy, x + dx
                    if 34 <= yy_ < 148 and 30 <= xx_ < 116 and lit[yy_, xx_] == 0:
                        frame[yy_, xx_] = (240, 244, 255) if k > 1 else (170, 180, 210)

        # candle flames
        st = candle_state[(f // 3) % len(candle_state)]
        for i, cx in enumerate((158, 322)):
            h = 3 + st[i] % 2
            dxo = -1 if st[i] == 2 else 0
            frame[67 - h:67, cx + dxo:cx + dxo + 2] = (255, 190, 70)
            frame[67 - h + 1:67, cx:cx + 1] = (255, 245, 200)
            frame[66:68, cx - 1:cx + 3] = np.maximum(frame[66:68, cx - 1:cx + 3], 0) * 0.5 + np.array([255, 150, 50]) * 0.5

        # blinking lights
        for x, y, c, fr, ph in lights:
            v = 0.5 + 0.5 * math.sin(2 * math.pi * (tau * fr + ph))
            lvl = 1.0 if v > 0.66 else (0.55 if v > 0.33 else 0.22)
            cc = np.array(c, np.float32)
            frame[y, x] = cc * lvl + (1 - lvl) * cc * 0.2
            if lvl == 1.0:
                for dx, dy in ((1, 0), (-1, 0), (0, 1), (0, -1)):
                    if 0 <= y + dy < H and 0 <= x + dx < W:
                        frame[y + dy, x + dx] = frame[y + dy, x + dx] * 0.5 + cc * 0.5

        # tree star
        sv = 0.75 + 0.25 * math.sin(2 * math.pi * 2 * tau)
        sx, sy = 404, 38
        star = [(0, -4), (0, -3), (-1, -2), (0, -2), (1, -2), (-4, -1), (-3, -1), (-2, -1), (-1, -1), (0, -1),
                (1, -1), (2, -1), (3, -1), (4, -1), (-2, 0), (-1, 0), (0, 0), (1, 0), (2, 0), (-2, 1), (-1, 1),
                (1, 1), (2, 1), (-3, 2), (3, 2)]
        for dx, dy in star:
            frame[sy + dy, sx + dx] = np.array([255, 222, 90]) * sv
        frame[sy, sx] = (255, 250, 220)
        return frame.clip(0, 255).astype(np.uint8)

    if still:
        for f in (0, 75):
            Image.fromarray(render(f)).resize((W * SCALE, H * SCALE), Image.NEAREST).save(OUT / f"still_{f}.png")
        return

    loop_mp4 = OUT / "fireplace_loop_10s.mp4"
    proc = subprocess.Popen([
        "ffmpeg", "-y", "-loglevel", "error", "-f", "rawvideo", "-pix_fmt", "rgb24",
        "-s", f"{W}x{H}", "-r", str(FPS), "-i", "-",
        "-vf", f"scale={W * SCALE}:{H * SCALE}:flags=neighbor",
        "-c:v", "libx264", "-preset", "slow", "-crf", "16", "-pix_fmt", "yuv420p",
        "-g", str(FPS * 2), "-movflags", "+faststart", str(OUT / "video_only.mp4")], stdin=subprocess.PIPE)
    for f in range(N):
        proc.stdin.write(render(f).tobytes())
        if f % 50 == 0:
            print(f"frame {f}/{N}", flush=True)
    proc.stdin.close()
    proc.wait()

    wav = OUT / "fire_crackle_loop_10s.wav"
    make_audio(wav)

    subprocess.run(["ffmpeg", "-y", "-loglevel", "error", "-i", str(OUT / "video_only.mp4"), "-i", str(wav),
                    "-c:v", "copy", "-c:a", "aac", "-b:a", "192k", "-shortest", str(loop_mp4)], check=True)
    reps = LONG_MIN * 60 // SEC
    subprocess.run(["ffmpeg", "-y", "-loglevel", "error",
                    "-stream_loop", str(reps - 1), "-i", str(OUT / "video_only.mp4"),
                    "-stream_loop", str(reps - 1), "-i", str(wav),
                    "-c:v", "copy", "-c:a", "aac", "-b:a", "192k", "-movflags", "+faststart",
                    "-t", str(LONG_MIN * 60), str(OUT / f"fireplace_{LONG_MIN}min.mp4")], check=True)
    print("done")


# --------------------------------------------------------------------------
# audio: seamless fire crackle (all filtering done circularly via FFT)
# --------------------------------------------------------------------------
def make_audio(path):
    import wave
    n = SR * SEC
    ar = np.random.default_rng(99)
    freqs = np.fft.rfftfreq(n, 1 / SR)

    def shaped(noise, fn):
        return np.fft.irfft(np.fft.rfft(noise) * fn(freqs), n)

    out = np.zeros((2, n))
    t = np.arange(n) / n
    for ch in range(2):
        # low roar of the flames (brownish noise, lowpass ~400 Hz)
        roar = shaped(ar.standard_normal(n), lambda f: 1 / np.sqrt(1 + (f / 40) ** 2) / (1 + (f / 400) ** 4))
        roar /= np.abs(roar).max()
        env = 0.8 + 0.2 * np.sin(2 * np.pi * (3 * t + ch * 0.3)) * np.sin(2 * np.pi * (7 * t + 0.5))
        out[ch] += 0.30 * roar * env
        # soft hiss
        hiss = shaped(ar.standard_normal(n), lambda f: (f > 1500) / (1 + (f / 7000) ** 2))
        hiss /= np.abs(hiss).max()
        out[ch] += 0.035 * hiss

    # crackles and pops (placed circularly so the loop seam is invisible)
    def add_event(pos, length, amp, lo, hi, decay, pan):
        burst = ar.standard_normal(length)
        bf = np.fft.rfftfreq(length, 1 / SR)
        spec = np.fft.rfft(burst) * ((bf > lo) & (bf < hi))
        burst = np.fft.irfft(spec, length)
        burst /= (np.abs(burst).max() + 1e-9)
        burst *= np.exp(-np.arange(length) / (decay * SR)) * amp
        idx = (pos + np.arange(length)) % n
        out[0, idx] += burst * (1 - pan)
        out[1, idx] += burst * pan

    for _ in range(SEC * 14):        # small ticks
        add_event(int(ar.integers(n)), int(SR * 0.012), ar.uniform(0.05, 0.25), 1500, 9000, 0.002, ar.uniform(0.2, 0.8))
    for _ in range(SEC * 4):         # crackles
        p = int(ar.integers(n))
        for k in range(int(ar.integers(2, 6))):
            add_event(p + int(ar.integers(0, SR // 12)), int(SR * 0.03), ar.uniform(0.2, 0.55), 600, 7000, 0.006,
                      ar.uniform(0.25, 0.75))
    for _ in range(SEC // 2 + 2):    # occasional bigger pops
        add_event(int(ar.integers(n)), int(SR * 0.08), ar.uniform(0.55, 0.85), 150, 4000, 0.015, ar.uniform(0.3, 0.7))

    out /= np.abs(out).max() / 0.85
    pcm = (out.T * 32767).astype(np.int16)
    with wave.open(str(path), "wb") as w:
        w.setnchannels(2)
        w.setsampwidth(2)
        w.setframerate(SR)
        w.writeframes(pcm.tobytes())


if __name__ == "__main__":
    main(still="--still" in sys.argv)
