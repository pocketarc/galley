from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from socket import SOMAXCONN


class StaticFiles(SimpleHTTPRequestHandler):
    protocol_version = "HTTP/1.1"


class TestServer(ThreadingHTTPServer):
    # Two browsers fetching JavaScript files in parallel can overflow
    # the default connection queue.
    request_queue_size = SOMAXCONN


if __name__ == "__main__":
    directory = Path(__file__).resolve().parents[1] / "out"
    with TestServer(("127.0.0.1", 3001), partial(StaticFiles, directory=str(directory))) as server:
        server.serve_forever()
