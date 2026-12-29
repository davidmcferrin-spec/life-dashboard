"""Fetch one changelog URL with a timeout, conditional headers, and backoff."""

from __future__ import annotations

import http.client
import ipaddress
import socket
import ssl
import urllib.error
import urllib.request
from dataclasses import dataclass
from typing import Any, Callable
from urllib.parse import urlsplit

USER_AGENT = "life-dashboard digest (personal changelog monitor)"
TIMEOUT = 15
MAX_BYTES = 4_000_000
MAX_ATTEMPTS = 3

Transport = Callable[[str, dict[str, str]], "FetchResult"]


class UrlRejected(Exception):
    """The URL is not a public https page."""


@dataclass
class FetchResult:
    status: int = 0
    headers: dict[str, str] | None = None
    body: str = ""
    error: str | None = None
    content_type: str = ""

    def header(self, name: str) -> str | None:
        if not self.headers:
            return None
        want = name.lower()
        for key, value in self.headers.items():
            if key.lower() == want and value:
                return value
        return None


def _public_host(url: str) -> str:
    parts = urlsplit(url.strip())
    if parts.scheme != "https":
        raise UrlRejected("Only https URLs can be fetched.")
    if parts.username or parts.password:
        raise UrlRejected("URLs with a username are not fetched.")
    host = (parts.hostname or "").lower().rstrip(".")
    if host == "" or host == "localhost" or host.endswith(".local") or host.endswith(".internal"):
        raise UrlRejected("That host is not fetched.")
    return host


def public_addresses(url: str) -> list[str]:
    """The addresses behind the URL. One that is not public refuses the whole URL."""
    host = _public_host(url)
    try:
        addresses = [ipaddress.ip_address(host)]
    except ValueError:
        try:
            infos = socket.getaddrinfo(host, 443, type=socket.SOCK_STREAM)
        except (socket.gaierror, UnicodeError) as exc:
            raise UrlRejected("The host name did not resolve.") from exc
        addresses = []
        for info in infos:
            try:
                address = ipaddress.ip_address(info[4][0])
            except ValueError:
                continue
            if address not in addresses:
                addresses.append(address)
        if not addresses:
            raise UrlRejected("The host name did not resolve.")
    for ip in addresses:
        if not _public_ip(ip):
            raise UrlRejected("That host is not fetched.")
    return [str(ip) for ip in addresses]


def assert_public_url(url: str) -> str:
    public_addresses(url)
    return url


_NAT64 = ipaddress.ip_network("64:ff9b::/96")


def _public_ip(ip: ipaddress.IPv4Address | ipaddress.IPv6Address) -> bool:
    if isinstance(ip, ipaddress.IPv6Address):
        # These carry an IPv4 address, and that is the one that gets reached.
        inner = ip.ipv4_mapped or ip.sixtofour
        if inner is None and ip in _NAT64:
            inner = ipaddress.IPv4Address(int(ip) & 0xFFFFFFFF)
        if inner is not None:
            return _public_ip(inner)
    # is_global also covers the shared 100.64.0.0/10 range, which is_private does not.
    return ip.is_global and not (ip.is_multicast or ip.is_reserved)


def fetch_with_backoff(
    transport: Transport,
    url: str,
    etag: str | None,
    modified: str | None,
    sleep: Callable[[float], None] = lambda _seconds: None,
) -> FetchResult:
    headers = {
        "User-Agent": USER_AGENT,
        "Accept": "text/html,application/xhtml+xml,application/rss+xml,application/atom+xml,application/xml;q=0.9,*/*;q=0.8",
    }
    if etag:
        headers["If-None-Match"] = etag
    if modified:
        headers["If-Modified-Since"] = modified
    try:
        assert_public_url(url)
    except UrlRejected as exc:
        return FetchResult(error=str(exc))
    delay = 0.0
    last = FetchResult(error="The fetch failed.")
    for attempt in range(MAX_ATTEMPTS):
        if delay:
            sleep(delay)
        try:
            result = transport(url, headers)
        except UrlRejected as exc:
            return FetchResult(error=str(exc))
        except TimeoutError:
            last = FetchResult(error="The request timed out.")
            delay = float(2 ** attempt)
            continue
        except OSError:
            last = FetchResult(error="The host could not be reached.")
            delay = float(2 ** attempt)
            continue
        if result.status in (429, 502, 503, 504):
            last = result
            if result.error is None:
                last.error = _status_error(result.status)
            delay = _retry_delay(result, attempt)
            continue
        return result
    return last


class _PinnedConnection(http.client.HTTPSConnection):
    """Connects to the addresses that were checked. The certificate is still checked against the host name."""

    def __init__(self, host: str, *, addresses: list[str], tls: ssl.SSLContext, **kwargs: Any) -> None:
        super().__init__(host, context=tls, **kwargs)
        self._addresses = addresses
        self._tls = tls

    def connect(self) -> None:
        failure: OSError | None = None
        for address in self._addresses:
            try:
                raw = socket.create_connection((address, self.port), self.timeout)
            except OSError as exc:
                failure = exc
                continue
            try:
                self.sock = self._tls.wrap_socket(raw, server_hostname=self.host)
            except BaseException:
                raw.close()
                raise
            return
        raise failure or OSError("The host could not be reached.")


class _PinnedHandler(urllib.request.HTTPSHandler):
    """Looks the host up once per request, redirects included, so a second DNS answer is never used."""

    def https_open(self, req: urllib.request.Request) -> Any:
        addresses = public_addresses(req.full_url)
        tls = ssl.create_default_context()

        def connect(host: str, **kwargs: Any) -> _PinnedConnection:
            return _PinnedConnection(host, addresses=addresses, tls=tls, **kwargs)

        return self.do_open(connect, req)


class _HttpsRedirects(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, hdrs, newurl):  # type: ignore[no-untyped-def]
        _public_host(newurl)
        return super().redirect_request(req, fp, code, msg, hdrs, newurl)


def urllib_transport(url: str, headers: dict[str, str]) -> FetchResult:
    _public_host(url)
    # A proxy would look the name up itself, so none is used.
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), _PinnedHandler, _HttpsRedirects)
    request = urllib.request.Request(url, headers=headers, method="GET")
    try:
        with opener.open(request, timeout=TIMEOUT) as response:
            return _from_response(response.status, response.headers, response.read(MAX_BYTES + 1))
    except urllib.error.HTTPError as exc:
        raw = exc.read(MAX_BYTES + 1) if exc.fp is not None else b""
        return _from_response(exc.code, exc.headers, raw)
    except TimeoutError as exc:
        raise TimeoutError("The request timed out.") from exc
    except urllib.error.URLError as exc:
        reason = exc.reason
        if isinstance(reason, TimeoutError) or "timed out" in str(reason).lower():
            raise TimeoutError("The request timed out.") from exc
        raise OSError("The host could not be reached.") from exc


def _from_response(status: int, headers: object, raw: bytes) -> FetchResult:
    pairs = {}
    if headers is not None:
        items = headers.items() if hasattr(headers, "items") else []
        pairs = {str(key): str(value) for key, value in items}
    if len(raw) > MAX_BYTES:
        raw = raw[:MAX_BYTES]
    body = raw.decode("utf-8", "replace")
    content_type = ""
    for key, value in pairs.items():
        if key.lower() == "content-type":
            content_type = value
            break
    return FetchResult(status=status, headers=pairs, body=body, content_type=content_type)


def _status_error(status: int) -> str:
    if status == 429:
        return "The host asked us to slow down (HTTP 429)."
    return f"The host returned HTTP {status}."


def _retry_delay(result: FetchResult, attempt: int) -> float:
    raw = result.header("Retry-After") or ""
    if raw.isdigit():
        seconds = int(raw)
        if 0 < seconds <= 30:
            return float(seconds)
    return float(2 ** attempt)
