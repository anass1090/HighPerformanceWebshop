"""Build video.mp4 (and subtitles.srt) from slides.html and script.md.

Runs inside the Docker image (see Dockerfile). For each slide:
1. Speak section N of script.md with edge-tts, and keep the time of every word.
2. Find when each animated element should appear (its data-at word in the voice-over).
3. Draw the slide in Chromium frame by frame (30 fps): animations plus subtitles.
4. Pipe the frames and the voice into ffmpeg as one clip.
Then join all clips into video.mp4.

Audio is cached by its text and voice, so only changed slides call edge-tts again.
"""
import asyncio
import hashlib
import json
import math
import os
import re
import subprocess
import sys
from pathlib import Path

import edge_tts
from playwright.async_api import async_playwright

ROOT = Path(__file__).resolve().parent
OUT = ROOT / "build"
VOICE = os.environ.get("VOICE", "en-US-AndrewNeural")
RATE = os.environ.get("RATE", "+0%")
FPS = 30
LEAD = 0.4    # seconds before the voice starts on each slide
PAUSE = 0.9   # seconds after the voice ends
STAGGER = 0.15  # seconds between elements that share a cue


def norm(word: str) -> str:
    return re.sub(r"[^a-z0-9]", "", word.lower())


def read_script() -> dict[int, list[dict]]:
    """Each slide becomes a list of units: {"spoken": [words], "shown": text}."""
    text = (ROOT / "script.md").read_text()
    parts = re.split(r"^## (\d+)\s*$", text, flags=re.M)
    slides = {}
    for n, body in zip(parts[1::2], parts[2::2]):
        units = []
        for m in re.finditer(r"\{([^|}]+)\|([^}]+)\}(\S*)|(\S+)", " ".join(body.split())):
            if m.group(4):
                units.append({"spoken": [m.group(4)], "shown": m.group(4)})
            else:
                units.append({"spoken": m.group(1).split(), "shown": m.group(2) + m.group(3)})
                units[-1]["spoken"][-1] += m.group(3)  # keep trailing punctuation for the voice
        if units:
            slides[int(n)] = units
    return slides


async def speak(text: str, mp3: Path, words_json: Path) -> list[dict]:
    if mp3.exists() and words_json.exists():
        return json.loads(words_json.read_text())
    for attempt in range(1, 6):  # the voice service sometimes drops a connection
        try:
            audio, words = bytearray(), []
            async for msg in edge_tts.Communicate(text, VOICE, rate=RATE, boundary="WordBoundary").stream():
                if msg["type"] == "audio":
                    audio += msg["data"]
                elif msg["type"] == "WordBoundary":
                    words.append({"text": msg["text"], "t": msg["offset"] / 1e7, "d": msg["duration"] / 1e7})
            break
        except edge_tts.exceptions.EdgeTTSException as e:
            if attempt == 5:
                raise
            print(f"  voice service error ({e.__class__.__name__}), retry {attempt}", flush=True)
            await asyncio.sleep(3 * attempt)
    mp3.write_bytes(audio)
    words_json.write_text(json.dumps(words))
    return words


def align(units: list[dict], words: list[dict]) -> list[float]:
    """Time (seconds) of every spoken token, matched to the voice service's word timings."""
    tokens = [norm(w) for u in units for w in u["spoken"]]
    times: list[float | None] = [None] * len(tokens)
    j = 0
    for w in words:
        target = norm(w["text"])
        for k in range(j, min(j + 6, len(tokens))):
            if tokens[k] and (tokens[k] == target or tokens[k].startswith(target) or target.startswith(tokens[k])):
                times[k] = w["t"]
                j = k + 1
                break
    last = 0.0
    for k, t in enumerate(times):  # tokens without a match get the time of the one before
        times[k] = last = t if t is not None else last
    return times


def cue_times(cues: list[str | None], tokens: list[str], times: list[float]) -> list[float]:
    starts, pos, prev_cue, prev_t = [], 0, None, 0.0
    for i, cue in enumerate(cues):
        if cue is None:
            t = i * STAGGER - LEAD + 0.1
        elif cue == prev_cue:
            t = prev_t + STAGGER
        else:
            key = norm(cue)
            hits = [k for k in range(pos, len(tokens)) if tokens[k] == key] or [k for k, w in enumerate(tokens) if w == key]
            if not hits:
                print(f"  warning: cue '{cue}' not in the voice-over, shown at the start", flush=True)
                t = prev_t
            else:
                pos = hits[0] + 1
                t = times[hits[0]]
        starts.append(t + LEAD)
        prev_cue, prev_t = cue, t
    return starts


def caption_chunks(units: list[dict], times: list[float], words: list[dict]) -> list[dict]:
    unit_t, k = [], 0
    for u in units:
        unit_t.append(times[k] + LEAD)
        k += len(u["spoken"])
    chunks, cur = [], []
    for i, u in enumerate(units):
        cur.append({"text": u["shown"], "t": unit_t[i]})
        text = u["shown"]
        if text[-1] in ".?!:" or len(cur) >= 8 or (len(cur) >= 5 and text[-1] in ",;"):
            chunks.append(cur)
            cur = []
    if cur:
        chunks.append(cur)
    voice_end = (words[-1]["t"] + words[-1]["d"] if words else 0) + LEAD
    return [
        {"start": c[0]["t"], "end": chunks[i + 1][0]["t"] if i + 1 < len(chunks) else voice_end + 0.3, "words": c}
        for i, c in enumerate(chunks)
    ]


def duration(path: Path) -> float:
    out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", str(path)],
                         capture_output=True, text=True, check=True).stdout
    return float(out)


def srt_time(t: float) -> str:
    ms = round(t * 1000)
    return f"{ms // 3600000:02}:{ms // 60000 % 60:02}:{ms // 1000 % 60:02},{ms % 1000:03}"


async def render(page, n: int, mp3: Path, length: float, mp4: Path) -> None:
    frames = math.ceil(length * FPS)
    ffmpeg = subprocess.Popen([
        "ffmpeg", "-y", "-loglevel", "error",
        "-f", "image2pipe", "-c:v", "png", "-framerate", str(FPS), "-i", "-",
        "-i", str(mp3),
        "-af", f"adelay={int(LEAD * 1000)}:all=1,loudnorm=I=-16:TP=-1.5:LRA=11,apad=whole_dur={length}",
        "-t", f"{frames / FPS:.3f}",
        "-c:v", "libx264", "-preset", "medium", "-crf", "18", "-pix_fmt", "yuv420p", "-r", str(FPS),
        "-c:a", "aac", "-b:a", "192k", "-ar", "48000", "-ac", "2",
        str(mp4),
    ], stdin=subprocess.PIPE)
    last_state, png, shots = None, b"", 0
    for f in range(frames):
        state = await page.evaluate("t => draw(t)", f / FPS)
        if state != last_state:
            png = await page.screenshot(type="png")
            last_state = state
            shots += 1
        ffmpeg.stdin.write(png)
    ffmpeg.stdin.close()
    if ffmpeg.wait() != 0:
        sys.exit(f"ffmpeg failed on slide {n}")
    print(f"  {frames} frames, {shots} drawn", flush=True)


async def main() -> None:
    slides = read_script()
    OUT.mkdir(exist_ok=True)
    (OUT / "audio").mkdir(exist_ok=True)

    clips, srt, offset = [], [], 0.0
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path="/usr/bin/chromium", args=["--force-color-profile=srgb"])
        page = await browser.new_page(viewport={"width": 1920, "height": 1080})
        await page.goto(f"file://{ROOT}/slides.html")
        await page.evaluate("document.fonts.ready")

        for n, units in sorted(slides.items()):
            print(f"Slide {n}", flush=True)
            spoken = " ".join(w for u in units for w in u["spoken"])
            key = hashlib.sha1(f"{VOICE}|{RATE}|{spoken}".encode()).hexdigest()[:12]
            mp3, words_json = OUT / "audio" / f"{n:02}-{key}.mp3", OUT / "audio" / f"{n:02}-{key}.json"
            words = await speak(spoken, mp3, words_json)

            tokens = [norm(w) for u in units for w in u["spoken"]]
            times = align(units, words)
            starts = cue_times(await page.evaluate("n => slideCues(n)", n), tokens, times)
            chunks = caption_chunks(units, times, words)
            await page.evaluate("([n, s, c]) => setup(n, s, c)", [n, starts, chunks])

            length = LEAD + duration(mp3) + PAUSE
            mp4 = OUT / f"clip{n:02}.mp4"
            await render(page, n, mp3, length, mp4)
            await page.screenshot(path=str(OUT / f"slide{n:02}.png"))  # last frame, for checking
            clips.append(mp4)

            for c in chunks:
                srt.append((offset + c["start"], offset + c["end"], " ".join(w["text"] for w in c["words"])))
            offset += math.ceil(length * FPS) / FPS
        await browser.close()

    concat = OUT / "clips.txt"
    concat.write_text("".join(f"file '{c.name}'\n" for c in clips))
    subprocess.run(["ffmpeg", "-y", "-loglevel", "error", "-f", "concat", "-safe", "0", "-i", str(concat), "-c", "copy",
                    "-movflags", "+faststart", str(ROOT / "video.mp4")], check=True)
    (ROOT / "subtitles.srt").write_text(
        "\n".join(f"{i}\n{srt_time(a)} --> {srt_time(b)}\n{text}\n" for i, (a, b, text) in enumerate(srt, 1)))
    print(f"Done: video.mp4 ({duration(ROOT / 'video.mp4'):.0f} seconds) and subtitles.srt")


asyncio.run(main())
