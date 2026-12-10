#!/usr/bin/env bash
# Trims the waiting periods listed in out/cuts.json from out/raw.webm → out/codi-checkout-demo.mp4
# Needs a full ffmpeg: FFMPEG=/path/to/ffmpeg (default: ffmpeg on PATH).
set -eu
AUDIO_DIR="${AUDIO_DIR:-audio}"  # folder with one <scene-id>.mp3 per scene; scenes without a file stay silent
cd "$(dirname "$0")"
FF="${FFMPEG:-ffmpeg}"
export AUDIO_DIR
dur=$("$FF" -i out/raw.webm 2>&1 | sed -n 's/.*Duration: \([0-9:.]*\).*/\1/p' | awk -F: '{print $1*3600+$2*60+$3}')
if [ -z "$dur" ] || [ "$dur" = "0" ]; then  # webm from the recorder may lack a duration header
  dur=$("$FF" -i out/raw.webm -f null - 2>&1 | grep -o 'time=[0-9:.]*' | tail -1 | cut -d= -f2 | awk -F: '{print $1*3600+$2*60+$3}')
fi
filter=$(python3 - "$dur" <<'PY'
import json, os, sys
dur = float(sys.argv[1]); cuts = sorted(json.load(open("out/cuts.json")))
adir = os.environ.get("AUDIO_DIR", "audio")
marks = json.load(open("out/marks.json")) if os.path.exists("out/marks.json") else []
marks = [m for m in marks if os.path.exists(f"{adir}/{m[0]}.mp3")]
keep, t = [], 0.0
for a, b in cuts:
    if a > t: keep.append((t, a))
    t = max(t, b)
if t < dur: keep.append((t, dur))
v = [f"[0:v]trim={a:.3f}:{b:.3f},setpts=PTS-STARTPTS[v{i}]" for i, (a, b) in enumerate(keep)]
graph = ";".join(v) + ";" + "".join(f"[v{i}]" for i in range(len(keep))) + f"concat=n={len(keep)}:v=1:a=0[vout]"
# narration: each clip starts where its scene starts, shifted by the time cut before it
def shift(x):
    return x - sum(max(0.0, min(b, x) - a) for a, b in cuts if a < x)
inputs = []
for i, (sid, at) in enumerate(marks, start=1):
    ms = int(round(shift(at) * 1000))
    graph += f";[{i}:a]adelay={ms}|{ms}[a{i}]"
    inputs.append(f"{adir}/{sid}.mp3")
if marks:
    graph += ";" + "".join(f"[a{i}]" for i in range(1, len(marks) + 1)) + f"amix=inputs={len(marks)}:normalize=0,apad[aout]"
print(graph)
print("\n".join(inputs), file=open("out/audio-inputs.txt", "w"))
PY
)
audio_args=()
while IFS= read -r f; do [ -n "$f" ] && audio_args+=(-i "$f"); done < out/audio-inputs.txt
maps=(-map "[vout]")
if [ ${#audio_args[@]} -gt 0 ]; then maps+=(-map "[aout]" -c:a aac -b:a 160k -shortest); fi
"$FF" -loglevel error -y -i out/raw.webm "${audio_args[@]}" -filter_complex "$filter" "${maps[@]}" \
  -c:v libx264 -preset slow -crf 20 -pix_fmt yuv420p -r 30 -movflags +faststart out/codi-checkout-demo.mp4
final=$("$FF" -i out/codi-checkout-demo.mp4 2>&1 | sed -n 's/.*Duration: \([0-9:.]*\).*/\1/p')
echo "out/codi-checkout-demo.mp4  ($final)"
