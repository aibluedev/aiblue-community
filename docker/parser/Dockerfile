FROM python:3.13-alpine@sha256:bf12ecc0bea3f171d55145dd02c78b5eeb09f30ee2ac9cc2b4c9e4e8f5e30741
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
RUN apk add --no-cache poppler-utils=25.12.0-r1 ffmpeg tesseract-ocr=5.5.2-r0 tesseract-ocr-data-eng=5.5.2-r0 tesseract-ocr-data-por=5.5.2-r0 py3-pillow=12.2.0-r0 && rm -f /var/log/apk.log
COPY requirements.txt /pdf-security-requirements.txt
RUN python -m pip install --no-cache-dir --no-compile --no-deps --require-hashes --only-binary=:all: --target=/opt/pdf-security -r /pdf-security-requirements.txt
ENV PYTHONPATH=/opt/pdf-security
COPY pdf_security.py /pdf_security.py
COPY parser.py /parser.py
COPY spreadsheet.py /spreadsheet.py
COPY NOTICE-SPREADSHEETS.md /opt/parser-notices/NOTICE-SPREADSHEETS.md
USER 82:82
CMD ["/usr/bin/python3", "-B", "/parser.py"]
