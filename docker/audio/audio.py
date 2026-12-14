"""Offline, bounded audio validation/normalization. No credentials, network or document jobs."""
import array
import hashlib
import json
import os
from pathlib import Path
import re
import resource
import subprocess
import sys
import tempfile
import time
import wave

ROOT = Path('/exchange')
MAX_BYTES = 24000000
MAX_WAV = 4000000
MAX_RECORDING_BYTES = 200000000
MAX_RECORDING_WAV = 115200100
FORMATS = 'wav,mp3,matroska,webm,mov,mp4,m4a,3gp,3g2,mj2,ogg'


def limits(max_wav=MAX_WAV, cpu=30):
    resource.setrlimit(resource.RLIMIT_AS, (256 * 1024**2, 256 * 1024**2))
    resource.setrlimit(resource.RLIMIT_CPU, (cpu, cpu))
    resource.setrlimit(resource.RLIMIT_FSIZE, (max_wav, max_wav))


def validate(raw_path, wav_path, sha):
    max_wav = MAX_WAV
    max_seconds = 120
    if raw_path.is_symlink() or wav_path.is_symlink() or not 64 <= raw_path.stat().st_size <= MAX_BYTES:
        raise ValueError('voice_audio_limit')
    raw = raw_path.read_bytes()
    if hashlib.sha256(raw).hexdigest() != sha:
        raise ValueError('voice_validation_failed')
    with tempfile.TemporaryFile() as output:
        subprocess.run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-format_whitelist', FORMATS, '-show_entries', 'stream=codec_type', '-of', 'json', str(raw_path)], stdout=output, stderr=subprocess.DEVNULL, timeout=10, check=True, preexec_fn=lambda: limits(max_wav))
        output.seek(0)
        probe = output.read(10001)
    if len(probe) > 10000:
        raise ValueError('voice_audio_limit')
    kinds = [s['codec_type'] for s in json.loads(probe)['streams']]
    if kinds != ['audio']:
        raise ValueError('voice_audio_format')
    # Decode the entire bounded input, including MediaRecorder WebM without duration metadata.
    # Never truncate a longer recording with -t. Overflow fails, rather than claiming full processing.
    subprocess.run(['ffmpeg', '-nostdin', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-format_whitelist', FORMATS, '-i', str(raw_path), '-map', '0:a:0', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', '-f', 'wav', str(wav_path)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=40, check=True, preexec_fn=lambda: limits(max_wav))
    if wav_path.stat().st_size > max_wav:
        raise ValueError('voice_audio_limit')
    with wave.open(str(wav_path), 'rb') as wav:
        seconds = wav.getnframes() / wav.getframerate()
        samples = array.array('h', wav.readframes(wav.getnframes()))
    if sys.byteorder != 'little':
        samples.byteswap()
    if not 0.2 <= seconds <= max_seconds:
        raise ValueError('voice_audio_limit')
    # This detects digital silence/very low signal, not language or guaranteed human speech.
    peak = max((abs(v) for v in samples), default=0)
    return {'status': 'ready', 'seconds': seconds, 'signal_present': peak > 8, 'wav_sha256': hashlib.sha256(wav_path.read_bytes()).hexdigest()}


def digest(path):
    with path.open('rb') as file:
        return hashlib.file_digest(file, 'sha256').hexdigest()


def prepare_recording(raw_path, root, stem, sha):
    """One full offline decode; at most six overlapping bounded provider inputs. No AI."""
    if raw_path.is_symlink() or not 64 <= raw_path.stat().st_size <= MAX_RECORDING_BYTES or digest(raw_path) != sha:
        raise ValueError('transcription_source_integrity')
    with tempfile.TemporaryFile() as output:
        subprocess.run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-format_whitelist', FORMATS, '-show_entries', 'stream=codec_type', '-of', 'json', str(raw_path)], stdout=output, stderr=subprocess.DEVNULL, timeout=10, check=True, preexec_fn=limits)
        output.seek(0)
        probe = output.read(10001)
    if len(probe) > 10000 or [s.get('codec_type') for s in json.loads(probe).get('streams', [])] != ['audio']:
        raise ValueError('transcription_audio_format')
    normalized = root / (stem + '.recording.wav')
    paths = []
    try:
        subprocess.run(['ffmpeg', '-nostdin', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-format_whitelist', FORMATS, '-i', str(raw_path), '-map', '0:a:0', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', '-f', 'wav', str(normalized)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=120, check=True, preexec_fn=lambda: limits(MAX_RECORDING_WAV, 90))
        if normalized.stat().st_size > MAX_RECORDING_WAV:
            raise ValueError('transcription_duration_limit')
        segments = []
        peak = 0
        with wave.open(str(normalized), 'rb') as recording:
            rate = recording.getframerate()
            frames = recording.getnframes()
            seconds = frames / rate
            if not 0.2 <= seconds <= 3600:
                raise ValueError('transcription_duration_limit')
            for ordinal, core_start in enumerate(range(0, frames, 600 * rate), 1):
                core_end = min(frames, core_start + 600 * rate)
                start = max(0, core_start - int(2.5 * rate))
                end = min(frames, core_end + int(2.5 * rate))
                recording.setpos(start)
                content = recording.readframes(end - start)
                if len(content) != (end - start) * 2:
                    raise ValueError('transcription_decode_incomplete')
                samples = array.array('h', content)
                if sys.byteorder != 'little':
                    samples.byteswap()
                peak = max(peak, max((abs(v) for v in samples), default=0))
                path = root / f'{stem}.segment-{ordinal:04d}.wav'
                paths.append(path)
                with wave.open(str(path), 'wb') as out:
                    out.setnchannels(1)
                    out.setsampwidth(2)
                    out.setframerate(rate)
                    out.writeframes(content)
                if path.stat().st_size > 19400000:
                    raise ValueError('transcription_segment_limit')
                segments.append({'ordinal': ordinal, 'start_seconds': start / rate, 'end_seconds': end / rate, 'core_start_seconds': core_start / rate, 'core_end_seconds': core_end / rate, 'file': path.name, 'bytes': path.stat().st_size, 'sha256': digest(path)})
        return {'status': 'ready', 'seconds': seconds, 'signal_present': peak > 8, 'segments': segments}
    except BaseException:
        for path in paths:
            path.unlink(missing_ok=True)
        raise
    finally:
        normalized.unlink(missing_ok=True)


def process(job):
    if job.is_symlink() or not re.fullmatch(r'[a-f0-9-]{36}\.audiojob', job.name):
        return
    stem = job.name.removesuffix('.audiojob')
    result = ROOT / (stem + '.audioresult')
    if result.exists():
        return
    try:
        if job.stat().st_size > 1000:
            raise ValueError('voice_validation_failed')
        req = json.loads(job.read_text())
        if req['id'] != stem:
            raise ValueError('voice_validation_failed')
        if req.get('profile') == 'recording':
            data = prepare_recording(ROOT / (stem + '.audio.bin'), ROOT, stem, req['sha256'])
        else:
            data = validate(ROOT / (stem + '.audio.bin'), ROOT / (stem + '.wav'), req['sha256'])
    except (ValueError, KeyError, OSError, subprocess.SubprocessError, wave.Error):
        data = {'status': 'failed', 'error': 'voice_audio_format_or_duration'}
    tmp = ROOT / (stem + '.audiowriting')
    tmp.write_text(json.dumps(data))
    os.replace(tmp, result)


if __name__ == '__main__':
    while True:
        (ROOT / 'audio-heartbeat').write_text(str(time.time()))
        for task in sorted(ROOT.glob('*.audiojob'))[:10]:
            process(task)
        # Only this service's expired scratch files; never document parser jobs or durable originals.
        for path in ROOT.iterdir():
            if re.fullmatch(r'[a-f0-9-]{36}\.(?:audiojob|audioresult|audiotmp|audiowriting|audio\.bin|wav|recording\.wav|segment-[0-9]{4}\.wav)', path.name) and time.time() - path.stat().st_mtime > 900:
                path.unlink(missing_ok=True)
        time.sleep(0.25)
