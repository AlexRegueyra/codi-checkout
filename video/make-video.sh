#!/usr/bin/env bash
# Trims the waiting periods listed in out/cuts.json from out/raw.webm → out/codi-checkout-demo.mp4
# Needs a full ffmpeg: FFMPEG=/path/to/ffmpeg (default: ffmpeg on PATH).
set -eu
cd "$(dirname "$0")"
FF="${FFMPEG:-ffmpeg}"
dur=$("$FF" -i out/raw.webm 2>&1 | sed -n 's/.*Duration: \([0-9:.]*\).*/\1/p' | awk -F: '{print $1*3600+$2*60+$3}')
if [ -z "$dur" ] || [ "$dur" = "0" ]; then  # webm from the recorder may lack a duration header
  dur=$("$FF" -i out/raw.webm -f null - 2>&1 | grep -o 'time=[0-9:.]*' | tail -1 | cut -d= -f2 | awk -F: '{print $1*3600+$2*60+$3}')
fi
filter=$(python3 - "$dur" <<'PY'
import json, sys
dur = float(sys.argv[1]); cuts = sorted(json.load(open("out/cuts.json")))
keep, t = [], 0.0
for a, b in cuts:
    if a > t: keep.append((t, a))
    t = max(t, b)
if t < dur: keep.append((t, dur))
parts = [f"[0:v]trim={a:.2f}:{b:.2f},setpts=PTS-STARTPTS[v{i}]" for i, (a, b) in enumerate(keep)]
print(";".join(parts) + ";" + "".join(f"[v{i}]" for i in range(len(keep))) + f"concat=n={len(keep)}:v=1:a=0[out]")
PY
)
"$FF" -loglevel error -y -i out/raw.webm -filter_complex "$filter" -map "[out]" \
  -c:v libx264 -preset slow -crf 20 -pix_fmt yuv420p -r 30 -movflags +faststart out/codi-checkout-demo.mp4
final=$("$FF" -i out/codi-checkout-demo.mp4 2>&1 | sed -n 's/.*Duration: \([0-9:.]*\).*/\1/p')
echo "out/codi-checkout-demo.mp4  ($final)"
