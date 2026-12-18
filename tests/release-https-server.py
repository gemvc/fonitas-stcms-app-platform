"""Isolated HTTPS release server for CI; no production network traffic."""
import functools
import http.server
import pathlib
import ssl
import sys

directory, cert, key, port_file = sys.argv[1:]
class ReleaseHandler(http.server.SimpleHTTPRequestHandler):
    def do_GET(self):
        # If a client followed the redirect it could obtain a fully valid release.
        if self.path == "/redirect/manifest.json":
            self.send_response(302)
            self.send_header("Location", "/manifest.json")
            self.end_headers()
            return
        if self.path in ("/redirect/manifest.sig", "/redirect/fonitas-selfhosted.zip"):
            self.path = self.path.removeprefix("/redirect")
        super().do_GET()


handler = functools.partial(ReleaseHandler, directory=directory)
with http.server.ThreadingHTTPServer(("127.0.0.1", 0), handler) as server:
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    pathlib.Path(port_file).write_text(str(server.server_port), encoding="ascii")
    server.serve_forever()
