FROM python:3.12-slim-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends chromium libatomic1 ffmpeg \
    fonts-inter fonts-jetbrains-mono fonts-noto-color-emoji fonts-dejavu-core \
 && rm -rf /var/lib/apt/lists/*

# Playwright drives Debian's Chromium (works on both x86 and ARM), so no browser download.
RUN pip install --no-cache-dir edge-tts==7.* playwright==1.*

ENV HOME=/tmp
WORKDIR /presentation
CMD ["python", "build.py"]
