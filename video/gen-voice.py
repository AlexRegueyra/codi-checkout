#!/usr/bin/env python3
"""Generates audio/<scene>.mp3 for each scene in narration.json with ElevenLabs.

Reads the API key from ~/elevenlabs-key.txt (never printed). Only regenerates scenes whose
spoken text changed (cache in audio/.said.json). Usage: python3 gen-voice.py [scene-id ...]
"""
import json, pathlib, re, sys, urllib.request

here = pathlib.Path(__file__).parent
d = json.loads((here / "narration.json").read_text())
key = (pathlib.Path.home() / "elevenlabs-key.txt").read_text().strip()
out = here / "audio"; out.mkdir(exist_ok=True)
cache_f = out / ".said.json"
cache = json.loads(cache_f.read_text()) if cache_f.exists() else {}

def say(t):
    for k in sorted(d["pronunciation"], key=len, reverse=True):
        t = re.sub(r"\b" + re.escape(k) + r"\b", d["pronunciation"][k], t)
    return t

only = set(a for a in sys.argv[1:] if not a.startswith("--"))
if "--mark" in sys.argv:  # record current files as up to date without regenerating
    for s in d["scenes"]:
        if s["id"] in only:
            cache[s["id"]] = [d["voice"]["id"], s.get("model", "eleven_multilingual_v2"), say(s["text"])]
    cache_f.write_text(json.dumps(cache, ensure_ascii=False, indent=1)); sys.exit()
for s in d["scenes"]:
    if only and s["id"] not in only:
        continue
    spoken, f = say(s["text"]), out / f"{s['id']}.mp3"
    model = s.get("model", "eleven_multilingual_v2")
    sig = [d["voice"]["id"], model, spoken]
    if not only and cache.get(s["id"]) == sig and f.exists():
        continue
    payload = {"text": spoken, "model_id": model}
    if model == "eleven_v3":
        payload["language_code"] = "es"
    else:
        payload["voice_settings"] = {"stability": 0.5, "similarity_boost": 0.75, "style": 0.2}
    body = json.dumps(payload).encode()
    req = urllib.request.Request(
        f"https://api.elevenlabs.io/v1/text-to-speech/{d['voice']['id']}?output_format=mp3_44100_128",
        data=body, headers={"xi-api-key": key, "Content-Type": "application/json"})
    f.write_bytes(urllib.request.urlopen(req, timeout=120).read())
    cache[s["id"]] = sig
    cache_f.write_text(json.dumps(cache, ensure_ascii=False, indent=1))
    print("✓", s["id"])
