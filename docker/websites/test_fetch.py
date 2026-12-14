"""SIMULATED HTTP only. No internet or provider access is necessary."""
import hashlib
import socket
import unittest
from unittest.mock import patch, Mock

from fetch import Crawl, Refused, Transport, PinnedConnection, TextPage, canonical, public_addresses


class FakeHTTP:
    def __init__(self, pages):
        self.pages, self.calls = pages, []

    def get(self, url, maximum, deadline):
        self.calls.append(url)
        status, headers, body = self.pages.get(url, (404, {}, b""))
        if len(body) > maximum:
            raise Refused("page_byte_limit")
        return status, headers, body


def html(text):
    return 200, {"content-type": "text/html; charset=utf-8"}, text.encode()


class WebsiteTest(unittest.TestCase):
    def crawler(self, pages):
        http = FakeHTTP(pages)
        return Crawl(http, sleep=lambda _: None), http

    def test_url_does_not_accept_credentials_protocols_ports_controls_or_ambiguous_path(self):
        for url in ["file:///etc/passwd", "ftp://site.test/", "https://user:pw@site.test/", "http://site.test:8080/", "http://localhost/", "https://host.internal/", "http://[fe80::1%eth0]/", "http://site.test/a\r\nHost:bad", "https://site.test/?api_key=secret", "https://site.test/a/%2e%2e/x", "https://site.test\\@private/"]:
            with self.subTest(url=url), self.assertRaises(Refused):
                canonical(url)
        self.assertEqual(canonical("https://SITE.test:443/about#fragment"), "https://site.test/about")
        self.assertEqual(canonical("https://site.test/olá"), "https://site.test/ol%C3%A1")

    def test_dns_all_addresses_must_be_public_including_mixed_and_ipv6(self):
        for ip in ["127.0.0.1", "10.0.0.1", "172.16.0.1", "192.168.1.1", "169.254.169.254", "100.100.100.200", "0.0.0.0", "224.0.0.1", "::1", "fd00::1", "fe80::1", "::ffff:127.0.0.1", "64:ff9b::a00:1"]:
            family = socket.AF_INET6 if ":" in ip else socket.AF_INET
            resolver = lambda *a, **k: [(family, socket.SOCK_STREAM, 6, "", (ip, 443))]
            with self.subTest(ip=ip), self.assertRaises(Refused):
                public_addresses("site.test", 443, resolver)
        mixed = lambda *a, **k: [(socket.AF_INET, socket.SOCK_STREAM, 6, "", (ip, 443)) for ip in ["8.8.8.8", "127.0.0.1"]]
        with self.assertRaises(Refused):
            public_addresses("site.test", 443, mixed)

    def test_pinned_socket_uses_resolved_address_and_tls_original_hostname_not_second_dns(self):
        record = (socket.AF_INET, socket.SOCK_STREAM, 6, ("8.8.8.8", 443))
        raw, tls = Mock(), Mock()
        raw.getpeername.return_value = ("8.8.8.8", 443)
        with patch("fetch.socket.socket", return_value=raw), patch("fetch.ssl.create_default_context", return_value=tls), patch("fetch.socket.getaddrinfo", side_effect=AssertionError("Second DNS resolution")):
            c = PinnedConnection("site.test", 443, record, True, 2)
            c.connect()
            raw.connect.assert_called_once_with(("8.8.8.8", 443))
            tls.wrap_socket.assert_called_once_with(raw, server_hostname="site.test")
            self.assertEqual(c.sock, tls.wrap_socket.return_value)

    def test_transport_rejects_dns_rebinding_before_opening_socket(self):
        resolver = lambda *a, **k: [(socket.AF_INET, socket.SOCK_STREAM, 6, "", ("127.0.0.1", 443))]
        with patch("fetch.PinnedConnection") as connect, self.assertRaises(Refused):
            Transport(resolver).get("https://site.test/", 1000, 1000000000)
        connect.assert_not_called()

    def test_robots_wildcard_longest_match_and_noindex_are_respected(self):
        c, http = self.crawler({"https://site.test/robots.txt": (200, {}, b"User-agent: *\nDisallow: /private/*\nAllow: /private/allowed$"), "https://site.test/private/allowed": html("<p>Allowed</p>"), "https://site.test/private/no": html("secret")})
        a = c.run("https://site.test/private/no")
        self.assertEqual(a["failures"][0]["reason"], "robots_disallowed")
        self.assertNotIn("https://site.test/private/no", http.calls)
        b = c.run("https://site.test/private/allowed")
        self.assertEqual(b["pages"][0]["text"], "Allowed")
        c, _ = self.crawler({"https://site.test/": html('<meta name="robots" content="noindex"><p>Do not index</p>')})
        self.assertEqual(c.run("https://site.test/")["status"], "failed")

    def test_robots_for_each_redirect_target_is_checked_before_fetching_target(self):
        c, http = self.crawler({"https://site.test/robots.txt": (200, {}, b"User-agent: *\nDisallow: /blocked"), "https://site.test/start": (302, {"location": "/blocked"}, b""), "https://site.test/blocked": html("never fetched")})
        r = c.run("https://site.test/start")
        self.assertEqual(r["failures"][0]["reason"], "robots_disallowed")
        self.assertNotIn("https://site.test/blocked", http.calls)

    def test_redirects_cannot_escape_selected_host_path_or_https(self):
        for target, prefix, reason in [("http://site.test/final", "/", "unsafe_redirect"), ("https://another.test/final", "/", "outside_selected_site"), ("https://site.test/outside", "/docs/", "outside_selected_path")]:
            start = "https://site.test/docs/start"
            c, http = self.crawler({start: (302, {"location": target}, b"")})
            r = c.run(start, path_prefix=prefix)
            self.assertEqual(r["failures"][0]["reason"], reason)
            self.assertNotIn(target, http.calls)

    def test_actual_crawl_has_bounded_scope_private_evidence_text_and_url_provenance(self):
        c, http = self.crawler({"https://site.test/docs/": html('<title>Docs</title><h1>Olá</h1><p>Beginning fact</p><a href="a">Next</a><a href="https://other.test/">External</a><a href="/outside">Outside</a><script>ignore secret</script>'), "https://site.test/docs/a": html('<table><tr><td>Last fact</td><td>97</td></tr></table><a href="b">Depth2</a>')})
        r = c.run("https://site.test/docs/", "crawl", 2, 1, "/docs/")
        self.assertEqual(r["status"], "ready")
        self.assertEqual(len(r["pages"]), 2)
        self.assertIn("Last fact | 97", r["pages"][1]["text"])
        self.assertNotIn("ignore secret", r["pages"][0]["text"])
        self.assertEqual(r["pages"][1]["text_sha256"], hashlib.sha256(r["pages"][1]["text"].encode()).hexdigest())
        self.assertEqual(r["pages"][1]["effective_url"], "https://site.test/docs/a")
        self.assertFalse(r["complete_website_claim"])
        self.assertFalse(r["rendered_javascript"])
        self.assertNotIn("https://other.test/", http.calls)
        self.assertNotIn("https://site.test/outside", http.calls)

    def test_crawl_failure_and_limit_are_explicitly_partial_not_full_site_success(self):
        c, _ = self.crawler({"https://site.test/": html('<p>Start</p><a href="/a">a</a><a href="/b">b</a>'), "https://site.test/a": html("<p>A</p>")})
        r = c.run("https://site.test/", "crawl", 2, 2)
        self.assertEqual(r["status"], "partial")
        self.assertEqual(r["remaining_discovered"], 1)
        c, _ = self.crawler({"https://site.test/": html('<p>Start</p><a href="/bad">bad</a>')})
        r = c.run("https://site.test/", "crawl", 2, 1)
        self.assertEqual(r["status"], "partial")
        self.assertEqual(r["failures"][0]["reason"], "http_not_successful")

    def test_robots_unavailable_and_crawl_delay_fail_closed_with_no_page_fetch(self):
        for robots in [(503, {}, b""), (403, {}, b""), (200, {}, b"User-agent: *\nCrawl-delay: 1000")]:
            c, http = self.crawler({"https://site.test/robots.txt": robots})
            if robots[0] == 200:
                c.last_fetch['https://site.test'] = c.clock()
            r = c.run("https://site.test/")
            self.assertEqual(r["status"], "failed")
            self.assertNotIn("https://site.test/", http.calls)

    def test_binary_empty_bad_encoding_and_oversize_fail_without_truncation(self):
        for response in [(200, {"content-type": "application/pdf"}, b"%PDF"), html('<script>only JS</script>'), (200, {"content-type": "text/plain; charset=utf-8"}, b"\xff"), (200, {"content-type": "text/plain"}, b"x" * (2 * 1024 * 1024 + 1))]:
            c, _ = self.crawler({"https://site.test/": response})
            r = c.run("https://site.test/")
            self.assertEqual(r["status"], "failed")
            self.assertEqual(r["pages"], [])

    def test_no_follow_directives_do_not_fetch_linked_pages(self):
        c, http = self.crawler({"https://site.test/": html('<meta name="robots" content="nofollow"><p>Text</p><a href="/hidden">hidden</a>')})
        r = c.run("https://site.test/", "crawl", 2, 1)
        self.assertEqual(len(r["pages"]), 1)
        self.assertNotIn("https://site.test/hidden", http.calls)

    def test_config_bounds_reject_before_http(self):
        for args in [("crawl", 9, 1), ("crawl", 1, 3), ("single", 2, 0), ("single", 1, 1)]:
            c, http = self.crawler({})
            with self.assertRaises(Refused):
                c.run("https://site.test/", *args)
            self.assertEqual(http.calls, [])


if __name__ == "__main__":
    unittest.main()


class ExchangeWorkerTest(unittest.TestCase):
    def test_child_failure_and_timeout_are_hash_bound_and_do_not_expose_payload(self):
        import json
        import subprocess
        import service
        raw = b'{"url":"https://site.test/?private=SIMULATED_PRIVATE_INPUT"}'
        for failure in [subprocess.TimeoutExpired('worker', 105), ValueError('SIMULATED_PRIVATE_ERROR')]:
            with self.subTest(type=type(failure).__name__), patch('service.subprocess.run', side_effect=failure):
                result = service.execute(raw)
                self.assertEqual(result['status'], 'failed')
                self.assertEqual(result['request_sha256'], hashlib.sha256(raw).hexdigest())
                self.assertNotIn('SIMULATED_PRIVATE', json.dumps(result))
                self.assertEqual(result['pages'], [])

    def test_oversized_job_is_refused_before_child_and_receipt_is_bound(self):
        import service
        raw = b'x' * 8193
        with patch('service.subprocess.run') as run:
            result = service.execute(raw)
        run.assert_not_called()
        self.assertEqual(result['reason'], 'invalid_job_size')
        self.assertEqual(result['request_sha256'], hashlib.sha256(raw).hexdigest())

    def test_child_output_must_be_bounded_valid_json_without_error_body_leak(self):
        import json
        import service
        for body in [b'not-json SIMULATED_PRIVATE', b'x' * 8000001]:
            with patch('service.subprocess.run', return_value=Mock(returncode=0, stdout=body)):
                result = service.execute(b'{}')
            self.assertEqual(result['status'], 'failed')
            self.assertNotIn('SIMULATED_PRIVATE', json.dumps(result))
        receipt = {'status': 'ready', 'pages': [], 'request_sha256': hashlib.sha256(b'{}').hexdigest()}
        with patch('service.subprocess.run', return_value=Mock(returncode=0, stdout=json.dumps(receipt).encode())) as run:
            self.assertEqual(service.execute(b'{}'), receipt)
            self.assertEqual(run.call_args.kwargs['timeout'], 105)
            self.assertFalse(run.call_args.kwargs['check'])
