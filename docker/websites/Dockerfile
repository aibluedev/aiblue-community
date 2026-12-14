# Public-site worker only: never mount app code, API keys, private objects or Core.
FROM python:3.13-alpine@sha256:bf12ecc0bea3f171d55145dd02c78b5eeb09f30ee2ac9cc2b4c9e4e8f5e30741
ARG SOURCE_SHA=unverified
ARG SOURCE_DATE_EPOCH
LABEL org.opencontainers.image.revision=$SOURCE_SHA
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
COPY requirements.txt PROTEGO-LICENSE /worker/
RUN test -e /etc/ssl/cert.pem \
    && python -m pip install --no-cache-dir --no-compile --require-hashes -r /worker/requirements.txt
COPY fetch.py execute.py service.py /worker/
USER 82:82
CMD ["python3", "-B", "/worker/service.py"]
