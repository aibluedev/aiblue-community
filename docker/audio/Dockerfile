FROM python:3.13-alpine@sha256:bf12ecc0bea3f171d55145dd02c78b5eeb09f30ee2ac9cc2b4c9e4e8f5e30741
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
RUN apk add --no-cache ffmpeg && rm -f /var/log/apk.log
COPY audio.py /audio.py
USER 82:82
CMD ["python", "-B", "/audio.py"]
