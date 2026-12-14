"""Bounded public-site ingestion. No provider credentials, cookies, rendering or models.

URLs/text are untrusted evidence. All connections pin a validated public IP;
redirects never inherit credentials and are independently admitted. Tests inject
an HTTP transport rather than relaxing the production address policy.
"""
import hashlib
import http.client
import ipaddress
import re
import socket
import ssl
import time
from collections import deque
from datetime import datetime, timezone
from html.parser import HTMLParser
from urllib.parse import quote, unquote, urljoin, urlsplit, urlunsplit

from protego import Protego

AGENT = "aiBlueKnowledgeBot/1.0"
MAX_PAGE_BYTES = 2 * 1024 * 1024
MAX_TOTAL_BYTES = 8 * 1024 * 1024
MAX_TEXT = 1000000
MAX_PAGES = 8
MAX_DEPTH = 2
MAX_SECONDS = 90


class Refused(Exception):
    """Only safe fixed reason codes; never interpolate URLs, headers or bodies."""


def canonical(url):
    if not isinstance(url, str) or len(url) > 2048 or re.search(r"[\s\x00-\x1f\x7f\\]", url):
        raise Refused("invalid_public_url")
    try:
        p = urlsplit(url)
        if p.scheme not in ("http", "https") or p.username is not None or p.password is not None:
            raise ValueError()
        host = (p.hostname or "").encode("idna").decode("ascii").lower().rstrip(".")
        if not host or "%" in host or host == "localhost" or host.endswith((".localhost", ".local", ".internal")):
            raise ValueError()
        port = p.port or (443 if p.scheme == "https" else 80)
        if port != (443 if p.scheme == "https" else 80):
            raise ValueError()
        if re.search(r"(?:^|&)(?:api[_-]?key|access_token|token|password|secret|signature)=", p.query, re.I):
            raise ValueError()
        if any(part in (".", "..") for part in unquote(p.path).replace("\\", "/").split("/")):
            raise ValueError()
        authority = "[" + host + "]" if ":" in host else host
        return urlunsplit((p.scheme, authority, quote(p.path or "/", safe="/%:@!$&'()*+,;=-._~"), quote(p.query, safe="%=&?/:@!$'()*+,;-._~"), ""))
    except (ValueError, UnicodeError):
        raise Refused("invalid_public_url") from None


def public_addresses(host, port, resolver=socket.getaddrinfo):
    try:
        records = resolver(host, port, type=socket.SOCK_STREAM)
    except OSError:
        raise Refused("dns_unavailable") from None
    allowed = []
    for family, socktype, protocol, _, address in records:
        try:
            ip = ipaddress.ip_address(address[0])
            # Also exclude IPv4-mapped IPv6, transition/translation ranges and multicast.
            if (not ip.is_global or ip.is_multicast or ip.is_reserved or ip.is_unspecified
                    or (ip.version == 6 and (ip.ipv4_mapped or ip.sixtofour or ip.teredo
                        or ip in ipaddress.ip_network("64:ff9b::/96")))):
                raise ValueError()
        except ValueError:
            raise Refused("private_or_reserved_destination") from None
        if family not in (socket.AF_INET, socket.AF_INET6):
            raise Refused("unsupported_address_family")
        allowed.append((family, socktype, protocol, address))
    if not allowed:
        raise Refused("dns_unavailable")
    return allowed


class PinnedConnection(http.client.HTTPConnection):
    def __init__(self, host, port, record, tls, timeout):
        super().__init__(host, port, timeout=timeout)
        self.record, self.tls = record, tls

    def connect(self):
        family, socktype, protocol, address = self.record
        raw = socket.socket(family, socktype, protocol)
        raw.settimeout(self.timeout)
        try:
            raw.connect(address)  # Actual pinned address: no second hostname resolution.
            if ipaddress.ip_address(raw.getpeername()[0]) != ipaddress.ip_address(address[0]):
                raise Refused("peer_address_mismatch")
            self.sock = ssl.create_default_context().wrap_socket(raw, server_hostname=self.host) if self.tls else raw
        except BaseException:
            raw.close()
            raise


class Transport:
    def __init__(self, resolver=socket.getaddrinfo):
        self.resolver = resolver

    def get(self, url, maximum, deadline):
        p = urlsplit(canonical(url))
        port = 443 if p.scheme == "https" else 80
        record = public_addresses(p.hostname, port, self.resolver)[0]
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise Refused("crawl_time_limit")
        c = PinnedConnection(p.hostname, port, record, p.scheme == "https", min(10, remaining))
        try:
            c.request("GET", p.path + ("?" + p.query if p.query else ""), headers={"User-Agent": AGENT, "Accept": "text/html,text/plain", "Accept-Encoding": "identity", "Connection": "close"})
            r = c.getresponse()
            headers = {k.lower(): v for k, v in r.getheaders()}
            if headers.get("content-encoding", "identity").lower() not in ("identity", ""):
                raise Refused("unsupported_content_encoding")
            body = bytearray()
            while True:
                if time.monotonic() >= deadline:
                    raise Refused("crawl_time_limit")
                block = r.read(min(65536, maximum + 1 - len(body)))
                if not block:
                    break
                body.extend(block)
                if len(body) > maximum:
                    raise Refused("page_byte_limit")
            return r.status, headers, bytes(body)
        except (OSError, ssl.SSLError, http.client.HTTPException, ValueError):
            raise Refused("http_transport_failed") from None
        finally:
            c.close()


class TextPage(HTMLParser):
    SKIP = {"script", "style", "noscript", "template", "form", "svg"}
    BREAK = {"p", "div", "h1", "h2", "h3", "h4", "li", "tr", "br", "section", "article"}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.text, self.links, self.title = [], [], []
        self.skip, self.in_title, self.nodes = [], False, 0
        self.noindex, self.nofollow = False, False

    def handle_starttag(self, tag, attrs):
        self.nodes += 1
        if self.nodes > 100000:
            raise Refused("html_node_limit")
        values = dict(attrs)
        if tag == "meta" and values.get("name", "").lower() in ("robots", "aiblueknowledgebot"):
            rules = values.get("content", "").lower()
            self.noindex |= "noindex" in rules or "none" in rules
            self.nofollow |= "nofollow" in rules or "none" in rules
        if self.skip:
            if tag in self.SKIP:
                self.skip.append(tag)
            return
        if tag in self.SKIP:
            self.skip.append(tag)
            return
        if tag == "title":
            self.in_title = True
        if tag in self.BREAK:
            self.text.append("\n")
        if tag in ("td", "th"):
            self.text.append(" | ")
        if tag == "a" and values.get("href") and "nofollow" not in values.get("rel", "").lower():
            if len(self.links) < 256:
                self.links.append(values["href"])

    def handle_endtag(self, tag):
        if self.skip:
            if tag == self.skip[-1]:
                self.skip.pop()
            return
        if tag == "title":
            self.in_title = False
        if tag in self.BREAK:
            self.text.append("\n")

    def handle_data(self, data):
        if not self.skip:
            (self.title if self.in_title else self.text).append(data)

    def extracted(self):
        return "\n".join(" ".join(line.split()) for line in "".join(self.text).splitlines() if line.strip())


class Crawl:
    def __init__(self, transport=None, clock=time.monotonic, sleep=time.sleep):
        self.transport = transport or Transport()
        self.clock, self.sleep = clock, sleep
        self.bytes = 0
        self.robots, self.last_fetch = {}, {}

    def fetch(self, url, host, deadline, maximum=MAX_PAGE_BYTES, path_prefix=None):
        for _ in range(4):
            url = canonical(url)
            if urlsplit(url).hostname != host:
                raise Refused("outside_selected_site")
            if path_prefix is not None:
                if not urlsplit(url).path.startswith(path_prefix):
                    raise Refused("outside_selected_path")
                self.robot(url, deadline)
            status, headers, body = self.transport.get(url, min(maximum, MAX_TOTAL_BYTES - self.bytes), deadline)
            self.bytes += len(body)
            if self.bytes > MAX_TOTAL_BYTES:
                raise Refused("crawl_byte_limit")
            if status not in (301, 302, 303, 307, 308):
                return url, status, headers, body
            target = canonical(urljoin(url, headers.get("location", "")))
            if target == url or (urlsplit(url).scheme == "https" and urlsplit(target).scheme != "https"):
                raise Refused("unsafe_redirect")
            url = target
        raise Refused("redirect_limit")

    def robot(self, url, deadline):
        p = urlsplit(url)
        origin = p.scheme + "://" + p.netloc
        if origin not in self.robots:
            _, status, _, body = self.fetch(origin + "/robots.txt", p.hostname, deadline, 512000)
            if status in (401, 403, 429) or status >= 500:
                raise Refused("robots_unavailable_or_denied")
            if status != 200 and status not in (404, 410):
                raise Refused("robots_unavailable_or_denied")
            self.robots[origin] = Protego.parse(body.decode("utf-8", "replace") if status == 200 else "")
        rules = self.robots[origin]
        if not rules.can_fetch(url, AGENT):
            raise Refused("robots_disallowed")
        delay = max(0.5, rules.crawl_delay(AGENT) or 0)
        rate = rules.request_rate(AGENT)
        if rate and rate.requests > 0:
            delay = max(delay, rate.seconds / rate.requests)
        if rules.visit_time(AGENT):
            # Constrained worker does not guess timezone/window interpretation.
            raise Refused("robots_visit_window_requires_review")
        wait = delay - (self.clock() - self.last_fetch.get(origin, -1000000000))
        if self.clock() + max(wait, 0) >= deadline:
            raise Refused("robots_delay_exceeds_time_limit")
        if wait > 0:
            self.sleep(wait)
        self.last_fetch[origin] = self.clock()

    def run(self, url, mode="single", pages=1, depth=0, path_prefix="/"):
        start = canonical(url)
        p = urlsplit(start)
        if mode not in ("single", "crawl") or not isinstance(pages, int) or not 1 <= pages <= MAX_PAGES or not isinstance(depth, int) or not 0 <= depth <= MAX_DEPTH:
            raise Refused("invalid_crawl_bounds")
        if mode == "single" and (pages != 1 or depth != 0):
            raise Refused("invalid_single_page_scope")
        if not isinstance(path_prefix, str) or not path_prefix.startswith("/") or "?" in path_prefix or "#" in path_prefix or len(path_prefix) > 512:
            raise Refused("invalid_path_scope")
        if not p.path.startswith(path_prefix):
            raise Refused("outside_selected_path")
        deadline = self.clock() + MAX_SECONDS
        todo, seen, results, failures, characters = deque([(start, 0)]), set(), [], [], 0
        while todo and len(seen) < pages:
            current, level = todo.popleft()
            if current in seen:
                continue
            seen.add(current)
            try:
                effective, status, headers, body = self.fetch(current, p.hostname, deadline, path_prefix=path_prefix)
                if not urlsplit(effective).path.startswith(path_prefix):
                    raise Refused("outside_selected_path")
                if status != 200:
                    raise Refused("http_access_denied" if status in (401, 403) else "http_not_successful")
                content_type = headers.get("content-type", "").split(";", 1)[0].strip().lower()
                if content_type not in ("text/html", "text/plain", "application/xhtml+xml"):
                    raise Refused("unsupported_public_page_type")
                match = re.search(r"charset\s*=\s*([\w-]+)", headers.get("content-type", ""), re.I)
                encoding = match.group(1) if match else "utf-8"
                try:
                    text = body.decode(encoding, "strict")
                except (LookupError, UnicodeError):
                    raise Refused("unsupported_or_invalid_text_encoding") from None
                html = TextPage()
                if content_type != "text/plain":
                    html.feed(text)
                    text = html.extracted()
                directives = headers.get("x-robots-tag", "").lower()
                if html.noindex or re.search(r"\b(noindex|none)\b", directives):
                    raise Refused("site_noindex_restriction")
                text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", text)
                if not text.strip():
                    raise Refused("no_static_text")
                if len(text) + characters > MAX_TEXT:
                    raise Refused("crawl_text_limit")
                characters += len(text)
                results.append({"url": current, "effective_url": effective, "title": "".join(html.title).strip()[:160], "retrieved_at": datetime.now(timezone.utc).isoformat(), "raw_sha256": hashlib.sha256(body).hexdigest(), "text_sha256": hashlib.sha256(text.encode()).hexdigest(), "text": text})
                if mode == "crawl" and level < depth and not html.nofollow and not re.search(r"\b(nofollow|none)\b", directives):
                    for link in html.links:
                        try:
                            target = canonical(urljoin(effective, link))
                            t = urlsplit(target)
                            if t.hostname == p.hostname and t.path.startswith(path_prefix) and target not in seen and len(todo) < 256:
                                todo.append((target, level + 1))
                        except Refused:
                            continue
            except Refused as e:
                failures.append({"url": current, "reason": str(e)})
                if self.clock() >= deadline or self.bytes >= MAX_TOTAL_BYTES:
                    break
        return {"parser": "bounded-public-web-v1", "status": "partial" if results and (failures or todo) else ("ready" if results else "failed"), "pages": results, "failures": failures, "attempted_pages": len(seen), "remaining_discovered": len(todo), "characters": characters, "transfer_bytes": self.bytes, "rendered_javascript": False, "complete_website_claim": False, "scope": {"url": start, "mode": mode, "max_pages": pages, "max_depth": depth, "path_prefix": path_prefix}}
