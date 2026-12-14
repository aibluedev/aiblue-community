import hashlib
import importlib.util
import math
from pathlib import Path
import struct
import subprocess
import tempfile
import unittest
import wave

spec = importlib.util.spec_from_file_location('audio_validator', Path(__file__).with_name('audio.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class AudioTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)

    def tearDown(self):
        self.temp.cleanup()

    def wav(self, seconds=1, silence=False):
        file = self.root / 'input.wav'
        with wave.open(str(file), 'wb') as out:
            out.setnchannels(1)
            out.setsampwidth(2)
            out.setframerate(16000)
            samples = bytes(int(seconds * 16000) * 2) if silence else b''.join(struct.pack('<h', int(8000 * math.sin(n * math.tau * 440 / 16000))) for n in range(int(seconds * 16000)))
            out.writeframes(samples)
        return file

    def inspect(self, path):
        return module.validate(path, self.root / 'normalized.wav', hashlib.sha256(path.read_bytes()).hexdigest())

    def test_pcm_normalizes_and_digital_silence_is_not_speech(self):
        result = self.inspect(self.wav(silence=True))
        self.assertEqual(result['seconds'], 1)
        self.assertFalse(result['signal_present'])
        self.assertEqual(result['wav_sha256'], hashlib.sha256((self.root / 'normalized.wav').read_bytes()).hexdigest())

    def test_signal_and_browser_webm_are_validated_by_decoding(self):
        source = self.wav()
        webm = self.root / 'browser.webm'
        subprocess.run(['ffmpeg', '-nostdin', '-v', 'error', '-i', str(source), '-c:a', 'libopus', '-f', 'webm', str(webm)], check=True)
        result = self.inspect(webm)
        self.assertTrue(result['signal_present'])
        self.assertAlmostEqual(result['seconds'], 1, places=1)

    def test_over_duration_is_rejected_without_truncation(self):
        with self.assertRaises((ValueError, subprocess.SubprocessError)):
            self.inspect(self.wav(121, silence=True))

    def test_digest_and_symlink_and_size_fail_closed(self):
        source = self.wav()
        with self.assertRaises(ValueError):
            module.validate(source, self.root / 'normalized.wav', '0' * 64)
        link = self.root / 'link.wav'
        link.symlink_to(source)
        with self.assertRaises(ValueError):
            self.inspect(link)
        huge = self.root / 'oversize.bin'
        with huge.open('wb') as out:
            out.truncate(24000001)
        with self.assertRaises(ValueError):
            module.validate(huge, self.root / 'normalized.wav', '0' * 64)

    def test_hour_recording_has_six_complete_contiguous_core_spans_and_bounded_overlap(self):
        source = self.wav(3600, silence=True)
        result = module.prepare_recording(source, self.root, 'synthetic-hour', module.digest(source))
        self.assertEqual(result['seconds'], 3600)
        self.assertFalse(result['signal_present'])
        self.assertEqual(len(result['segments']), 6)
        self.assertFalse((self.root / 'synthetic-hour.recording.wav').exists())
        end = 0
        for segment in result['segments']:
            self.assertEqual(segment['core_start_seconds'], end)
            end = segment['core_end_seconds']
            self.assertLessEqual(segment['bytes'], 19400000)
            path = self.root / segment['file']
            self.assertEqual(module.digest(path), segment['sha256'])
            with wave.open(str(path), 'rb') as audio:
                self.assertEqual(audio.getnframes() / audio.getframerate(), segment['end_seconds'] - segment['start_seconds'])
        self.assertEqual(end, 3600)
        self.assertEqual(result['segments'][0]['end_seconds'] - result['segments'][1]['start_seconds'], 5)

    def test_recording_more_than_an_hour_is_rejected_without_retaining_partial_segments(self):
        source = self.wav(3601, silence=True)
        with self.assertRaises((ValueError, subprocess.SubprocessError)):
            module.prepare_recording(source, self.root, 'too-long', module.digest(source))
        self.assertEqual(list(self.root.glob('too-long.segment-*')), [])
        self.assertFalse((self.root / 'too-long.recording.wav').exists())

    def test_fake_audio_and_digest_and_malicious_job_cannot_prepare_recording(self):
        source = self.wav()
        with self.assertRaises(ValueError):
            module.prepare_recording(source, self.root, 'bad', '0' * 64)
        text = self.root / 'fake.mp3'
        text.write_text('Not an audio file. ' * 20)
        with self.assertRaises((ValueError, subprocess.SubprocessError)):
            module.prepare_recording(text, self.root, 'fake', module.digest(text))
        source_link = self.root / 'linked.wav'
        source_link.symlink_to(source)
        with self.assertRaises(ValueError):
            module.prepare_recording(source_link, self.root, 'link', module.digest(source))

    def test_recording_formats_are_decoded_and_a_disguised_playlist_is_not_followed(self):
        source = self.wav()
        for extension, codec in [('mp3', 'libmp3lame'), ('m4a', 'aac'), ('ogg', 'libvorbis')]:
            target = self.root / ('sample.' + extension)
            subprocess.run(['ffmpeg', '-nostdin', '-v', 'error', '-i', str(source), '-c:a', codec, str(target)], check=True)
            result = module.prepare_recording(target, self.root, 'format-' + extension, module.digest(target))
            self.assertAlmostEqual(result['seconds'], 1, delta=0.1)
            self.assertTrue(result['signal_present'])
        playlist = self.root / 'disguised.mp3'
        playlist.write_text('#EXTM3U\n' + str(source) + '\n' + '#' * 100)
        with self.assertRaises((ValueError, subprocess.SubprocessError)):
            module.prepare_recording(playlist, self.root, 'playlist', module.digest(playlist))


if __name__ == '__main__':
    unittest.main()
