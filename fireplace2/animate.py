"""Animate the reference Christmas fireplace image into a seamless loop.

    python3 animate.py --still   # preview frames
    python3 animate.py           # full render (HD + pixel version + 10-min versions)

Every animated element is periodic in the loop length, so the video loops seamlessly.
"""
import math
import subprocess
import sys
from pathlib import Path

import cv2
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "fireplace"))
import make_fireplace as mf  # reuse the seamless crackle-audio generator  # noqa: E402
from masks import log_mask  # noqa: E402

HERE = Path(__file__).resolve().parent
OUT = HERE / "out"
FPS = 30
SEC = 20
N = FPS * SEC
LONG_MIN = 10
rng = np.random.default_rng(11)

SRC = cv2.imread(str(HERE / "reference.png")).astype(np.float32)   # BGR, 1672x941
H, W = SRC.shape[:2]
LUM = SRC @ np.array([0.114, 0.587, 0.299], np.float32)

# firebox crop
FX0, FX1, FY0, FY1 = 556, 1110, 392, 752
FIRE_BASE = 716
CROP = SRC[FY0:FY1, FX0:FX1]
CH, CW = CROP.shape[:2]
LOGS = log_mask(SRC.astype(np.uint8)).astype(bool)
LOGS_C = LOGS[FY0:FY1, FX0:FX1]


def smoothstep(e0, e1, x):
    t = np.clip((x - e0) / (e1 - e0), 0, 1)
    return t * t * (3 - 2 * t)


def noise_table(h, w, seed):
    return np.random.default_rng(seed).random((h, w)).astype(np.float32)


def sample_noise(tab, u, v):
    th, tw = tab.shape
    iu = np.floor(u).astype(np.int32)
    iv = np.floor(v).astype(np.int32)
    fu = u - iu
    fv = v - iv
    fu = fu * fu * (3 - 2 * fu)
    fv = fv * fv * (3 - 2 * fv)
    u0, u1 = iu % tw, (iu + 1) % tw
    v0, v1 = iv % th, (iv + 1) % th
    a = tab[v0, u0] * (1 - fu) + tab[v0, u1] * fu
    b = tab[v1, u0] * (1 - fu) + tab[v1, u1] * fu
    return a * (1 - fv) + b * fv


# ---------------------------------------------------------------- fire layers
lum_c = LUM[FY0:FY1, FX0:FX1]
ALPHA_SRC = smoothstep(125, 205, lum_c) * (~LOGS_C)
ALPHA_SRC[(FIRE_BASE + 4 - FY0):, :] = 0          # coals/grate stay static
ALPHA_SRC = cv2.GaussianBlur(ALPHA_SRC, (0, 0), 1.2)

# back wall without flames: inpaint the flame area, then soften
inp_mask = (cv2.dilate((ALPHA_SRC > 0.05).astype(np.uint8), np.ones((9, 9), np.uint8)) & (~LOGS_C)).astype(np.uint8)
inp_mask[(FIRE_BASE + 4 - FY0):, :] = 0
small = cv2.resize(CROP.astype(np.uint8), (CW // 2, CH // 2), interpolation=cv2.INTER_AREA)
small_m = cv2.resize(inp_mask * 255, (CW // 2, CH // 2), interpolation=cv2.INTER_NEAREST)
back = cv2.inpaint(small, small_m, 9, cv2.INPAINT_TELEA)
back = cv2.resize(back, (CW, CH), interpolation=cv2.INTER_CUBIC).astype(np.float32)
back = cv2.GaussianBlur(back, (0, 0), 3)
m3 = cv2.GaussianBlur(inp_mask.astype(np.float32), (0, 0), 4)[..., None]
BACK = CROP * (1 - m3) + back * m3 * 0.85

YY, XX = np.mgrid[0:CH, 0:CW].astype(np.float32)
YABS = YY + FY0
HFAC = np.clip((FIRE_BASE - YABS) / 300.0, 0, 1)        # 0 at base, 1 at top
NT1 = noise_table(16, 32, 1)
NT2 = noise_table(24, 48, 2)
NT3 = noise_table(12, 24, 3)

K_FLOW = 26          # flow cycles per loop (~0.77 s each)
D_FLOW = 46.0        # px of upward travel per cycle at the flame tips


def fire_frame(tau):
    # turbulence (periodic: tables wrap and scroll an integer number of times per loop)
    n1 = sample_noise(NT1, XX / 38.0, YY / 38.0 + tau * 16 * 3)
    n2 = sample_noise(NT2, XX / 17.0 + 7, YY / 17.0 + tau * 24 * 5)
    dx = ((n1 - 0.5) * 22 + (n2 - 0.5) * 9) * (0.25 + HFAC)
    dy_t = (n2 - 0.5) * 8 * HFAC
    col = np.zeros((CH, CW, 3), np.float32)
    alp = np.zeros((CH, CW), np.float32)
    for off in (0.0, 0.5):
        p = (tau * K_FLOW + off) % 1.0
        w = 1 - abs(2 * p - 1)
        dy = (p - 0.5) * D_FLOW * HFAC ** 0.8 + dy_t
        mx = (XX + dx).astype(np.float32)
        my = (YY + dy).astype(np.float32)
        c = cv2.remap(CROP, mx, my, cv2.INTER_LINEAR, borderMode=cv2.BORDER_REFLECT)
        a = cv2.remap(ALPHA_SRC, mx, my, cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=0)
        col += c * (w * a)[..., None]
        alp += a * w
    col = col / np.maximum(alp, 1e-4)[..., None]
    # breakup: rising noise that eats into the flame tips
    n3 = sample_noise(NT3, XX / 26.0, YY / 20.0 + tau * 12 * 7)
    brk = smoothstep(0.15, 0.75, n3 + 0.55 - 0.55 * HFAC)
    alp = np.clip(alp * (0.55 + 0.6 * brk), 0, 1)
    fl = flicker(tau)
    col = col * (0.92 + 0.12 * (fl - 1) / 0.15)
    # glow over the back wall
    glow = cv2.GaussianBlur(alp, (0, 0), 18)[..., None]
    base = BACK * (0.9 + 0.35 * glow * fl)
    out = base * (1 - alp[..., None]) + col * alp[..., None]
    out += glow * np.array([10, 60, 140], np.float32) * 0.35   # warm bloom (BGR)
    return out


def flicker(tau):
    return (1.0 + 0.06 * math.sin(2 * math.pi * 7 * tau + 0.4)
            + 0.045 * math.sin(2 * math.pi * 13 * tau + 2.1)
            + 0.03 * math.sin(2 * math.pi * 23 * tau + 4.0)
            + 0.025 * math.sin(2 * math.pi * 37 * tau + 1.0))


# ---------------------------------------------------------------- embers on logs/coals
ember_src = ((LUM > 95) & (SRC[..., 2] > SRC[..., 0] * 1.6)).astype(np.float32)
ember_zone = np.zeros((H, W), np.float32)
ember_zone[FIRE_BASE - 140:FY1, FX0:FX1] = 1
ember_zone *= np.maximum(LOGS.astype(np.float32), (np.arange(H) > FIRE_BASE)[:, None].astype(np.float32))
EMBER = cv2.GaussianBlur(ember_src * ember_zone, (0, 0), 1.0)
NTE = noise_table(20, 60, 4)
EY, EX = np.mgrid[0:H, 0:W].astype(np.float32)

# ---------------------------------------------------------------- room light
dist = np.sqrt((EX - 835) ** 2 + ((EY - 600) * 1.2) ** 2)
ROOM_GLOW = np.exp(-dist / 520.0)[..., None]

# ---------------------------------------------------------------- candles
CANDLES = [(295, 99), (457, 71), (522, 22), (1130, 22), (1194, 66), (1364, 106), (313, 726), (1342, 712)]
CANDLE_GLOW = []
for i, (cx, cy) in enumerate(CANDLES):
    g = np.exp(-((EX - cx) ** 2 + (EY - cy) ** 2) / (2 * 55.0 ** 2))
    CANDLE_GLOW.append(g.astype(np.float32))
CANDLE_PH = rng.random((len(CANDLES), 3))

# ---------------------------------------------------------------- fairy lights
b = (LUM > 225).astype(np.uint8)
b[FY0 - 5:FY1 + 5, FX0 - 5:FX1 + 5] = 0
for cx, cy in CANDLES:
    cv2.circle(b, (cx, cy), 26, 0, -1)
nlab, lab, st, cen = cv2.connectedComponentsWithStats(b)
N_GROUPS = 8
LIGHT_MAPS = [np.zeros((H, W), np.float32) for _ in range(N_GROUPS)]
for i in range(1, nlab):
    if st[i, 4] > 90:
        continue
    g = int(rng.integers(N_GROUPS))
    cx, cy = cen[i]
    r = max(3.0, math.sqrt(st[i, 4]) * 1.6)
    x0, x1 = int(max(cx - 4 * r, 0)), int(min(cx + 4 * r, W))
    y0, x_ = int(max(cy - 4 * r, 0)), None
    y1 = int(min(cy + 4 * r, H))
    gx, gy = np.meshgrid(np.arange(x0, x1), np.arange(y0, y1))
    LIGHT_MAPS[g][y0:y1, x0:x1] += np.exp(-((gx - cx) ** 2 + (gy - cy) ** 2) / (2 * r * r))
LIGHT_MAPS = [np.clip(m, 0, 1)[..., None] for m in LIGHT_MAPS]
LIGHT_F = [(int(rng.integers(2, 7)), rng.random()) for _ in range(N_GROUPS)]

# ---------------------------------------------------------------- sparks
SPARKS = [(rng.normal(835, 90), rng.random(), int(rng.integers(2, 6)), rng.uniform(180, 330), rng.random())
          for _ in range(40)]


_g = np.exp(-((np.arange(9) - 4.0) ** 2) / 3.0)
SPARK_STAMP = (np.outer(_g, _g)[..., None] * np.array([90, 200, 255], np.float32)).astype(np.float32)


def render(f):
    tau = f / N
    fl = flicker(tau)
    frame = SRC.copy()

    # room light flicker from the fire
    frame *= 1 + (fl - 1) * 0.55 * ROOM_GLOW

    # fire
    fire = fire_frame(tau)
    fire = fire * (1 - LOGS_C[..., None]) + frame[FY0:FY1, FX0:FX1] * LOGS_C[..., None]
    frame[FY0:FY1, FX0:FX1] = fire

    # embers pulse on logs and coals
    ne = sample_noise(NTE, EX[FY0:FY1, FX0:FX1] / 9.0, EY[FY0:FY1, FX0:FX1] / 9.0 + tau * 20 * 2)
    puls = (ne - 0.5) * 1.1 * EMBER[FY0:FY1, FX0:FX1]
    frame[FY0:FY1, FX0:FX1] *= 1 + puls[..., None] * np.array([0.3, 0.7, 0.9], np.float32)

    # candles
    for i, (cx, cy) in enumerate(CANDLES):
        a, b2, c = CANDLE_PH[i]
        s = (math.sin(2 * math.pi * (11 * tau + a)) * 0.5 + math.sin(2 * math.pi * (29 * tau + b2)) * 0.3
             + math.sin(2 * math.pi * (47 * tau + c)) * 0.2)
        # sway the flame
        x0, x1, y0, y1 = cx - 14, cx + 14, cy - 22, cy + 16
        py, px = np.mgrid[y0:y1, x0:x1].astype(np.float32)
        sway = s * 2.2 * np.clip((cy + 12 - py) / 30.0, 0, 1)
        patch = cv2.remap(frame, (px - sway).astype(np.float32),
                          (py + abs(s) * 1.2 * np.clip((cy + 12 - py) / 30.0, 0, 1)).astype(np.float32),
                          cv2.INTER_LINEAR)
        frame[y0:y1, x0:x1] = patch
        frame *= 1 + 0.09 * s * CANDLE_GLOW[i][..., None]

    # twinkling fairy lights
    for g in range(N_GROUPS):
        fr, ph = LIGHT_F[g]
        v = math.sin(2 * math.pi * (fr * tau + ph))
        frame *= 1 + 0.45 * v * LIGHT_MAPS[g]

    # sparks
    for x0, ph, cyc, top, ph2 in SPARKS:
        s = (tau * cyc + ph) % 1.0
        if s > 0.55:
            continue
        k = s / 0.55
        y = FIRE_BASE - 40 - k * top
        x = x0 + 14 * math.sin(2 * math.pi * (k * 1.5 + ph2))
        if FY0 + 6 < y < FY1 and FX0 + 6 < x < FX1 - 6:
            br = (1 - k) ** 1.5
            ix, iy = int(x), int(y)
            frame[iy - 4:iy + 5, ix - 4:ix + 5] += SPARK_STAMP * br

    return np.clip(frame, 0, 255).astype(np.uint8)


def ffmpeg_writer(path, vf):
    return subprocess.Popen([
        "ffmpeg", "-y", "-loglevel", "error", "-f", "rawvideo", "-pix_fmt", "bgr24", "-s", f"{W}x{H}",
        "-r", str(FPS), "-i", "-", "-vf", vf, "-c:v", "libx264", "-preset", "slow", "-crf", "18",
        "-pix_fmt", "yuv420p", "-g", str(FPS * 2), str(path)], stdin=subprocess.PIPE)


def mux(video, wav, out, long=False):
    cmd = ["ffmpeg", "-y", "-loglevel", "error"]
    if long:
        reps = LONG_MIN * 60 // SEC
        cmd += ["-stream_loop", str(reps - 1), "-i", str(video), "-stream_loop", str(reps - 1), "-i", str(wav),
                "-t", str(LONG_MIN * 60)]
    else:
        cmd += ["-i", str(video), "-i", str(wav), "-shortest"]
    cmd += ["-c:v", "copy", "-c:a", "aac", "-b:a", "192k", "-movflags", "+faststart", str(out)]
    subprocess.run(cmd, check=True)


def main():
    OUT.mkdir(exist_ok=True)
    if "--still" in sys.argv:
        for f in (0, 7, 14, 200):
            cv2.imwrite(str(OUT / f"still_{f}.png"), render(f))
        return
    hd = ffmpeg_writer(OUT / "_hd.mp4", "scale=1920:1080:flags=lanczos")
    px = ffmpeg_writer(OUT / "_px.mp4",
                       "scale=480:270:flags=area,scale=1920:1080:flags=neighbor")
    for f in range(N):
        fr = render(f).tobytes()
        hd.stdin.write(fr)
        px.stdin.write(fr)
        if f % 60 == 0:
            print(f"frame {f}/{N}", flush=True)
    for p in (hd, px):
        p.stdin.close()
        p.wait()
    mf.SEC = SEC
    wav = OUT / "fire_crackle_loop_20s.wav"
    mf.make_audio(wav)
    mux(OUT / "_hd.mp4", wav, OUT / "fireplace_hd_loop_20s.mp4")
    mux(OUT / "_px.mp4", wav, OUT / "fireplace_pixel_loop_20s.mp4")
    mux(OUT / "_hd.mp4", wav, OUT / f"fireplace_hd_{LONG_MIN}min.mp4", long=True)
    mux(OUT / "_px.mp4", wav, OUT / f"fireplace_pixel_{LONG_MIN}min.mp4", long=True)
    print("done")


if __name__ == "__main__":
    main()
