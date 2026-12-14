# Public website worker dependency provenance

The worker is original application code in `docker/websites`. It contains no
private Core, credentials, commercial source reference or customer uploads.
Python standard-library HTTP/HTML/socket/TLS modules implement the bounded static
fetcher. Python base image: `python:3.13-alpine` pinned to OCI index digest
`sha256:bf12ecc0bea3f171d55145dd02c78b5eeb09f30ee2ac9cc2b4c9e4e8f5e30741`.

Robots parser: **Protego0.7.0**, BSD-3-Clause; notice/license retained at
`docker/websites/PROTEGO-LICENSE`. Official PyPI distribution metadata:
https://pypi.org/pypi/Protego/0.7.0/json . Wheel
`protego-0.7.0-py3-none-any.whl`,13,714bytes,
SHA256 `944638aaee608f6c83fcad442695f3f9381a60be8d5007248f46b00f201fa5fc`.
`requirements.txt` fixes the version and verifies that hash during installation.
No runtime pip install or unpinned third-party crawler is used.

The official advisory https://github.com/scrapy/protego/security/advisories/GHSA-wjmf-p669-5m5p
identifies a robots-rule issue affecting older releases through0.6.1; this worker
uses0.7.0, not the affected version. This observation is not a guarantee against
all Python/OS/library vulnerabilities. Composer/npm audits cover their respective
locked ecosystems, not the worker OS or all Python packages.

The development AMD64 image and actual network-disabled tests are recorded in
`docs/evidence/website-knowledge/verification.json`. This is not a signed release
or an accepted combined application candidate. Before eventual packaging, extend
the controlled pilot image inventory/provenance/Compose contracts to include this
additional isolated worker, then run exact-candidate/rebuild/signature gates.
Do not silently append an unverified image to the existing signed pilot.
