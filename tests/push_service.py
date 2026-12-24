"""A stand-in for Google's or Apple's push service: takes messages over https and keeps them for the test to open."""
import http.server, ssl, threading, os, base64, json, http_ece, time
from cryptography.hazmat.primitives.asymmetric import ec, utils
from cryptography.hazmat.primitives import hashes, serialization
PORT = 18096
got, answer, wait = [], {}, {}
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(s):
        body = s.rfile.read(int(s.headers['Content-Length'])); name = s.path.split('/')[-1]
        if wait.get(name): time.sleep(wait[name])
        got.append({'name': name, 'body': body, 'headers': {k.lower(): v for k, v in s.headers.items()}})
        s.send_response(answer.get(name, 201)); s.send_header('Content-Length', '0'); s.end_headers()
    def log_message(s, *a): pass
def start():
    srv = http.server.ThreadingHTTPServer(('127.0.0.1', PORT), H)
    c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain('cert/cert.pem', 'cert/key.pem')
    srv.socket = c.wrap_socket(srv.socket, server_side=True)
    threading.Thread(target=srv.serve_forever, daemon=True).start(); return srv
b64 = lambda b: base64.urlsafe_b64encode(b).decode().rstrip('=')
unb64 = lambda t: base64.urlsafe_b64decode(t + '=' * (-len(t) % 4))
class Device:
    """What a browser keeps: its own key pair, and the address it hands out"""
    def __init__(s, name):
        s.name = name; s.key = ec.generate_private_key(ec.SECP256R1()); s.auth = os.urandom(16)
        s.point = s.key.public_key().public_bytes(serialization.Encoding.X962, serialization.PublicFormat.UncompressedPoint)
        s.endpoint = f'https://localhost:{PORT}/send/{name}'
        s.json = {'endpoint': s.endpoint, 'keys': {'p256dh': b64(s.point), 'auth': b64(s.auth)}}
    def messages(s):
        return [json.loads(http_ece.decrypt(m['body'], private_key=s.key, auth_secret=s.auth, version='aes128gcm')) for m in got if m['name'] == s.name]
def token(message):
    """Checks the signature the way a push service does. Returns what it says and the portal's key."""
    t, k = [part.split('=', 1)[1] for part in message['headers']['authorization'].removeprefix('vapid ').split(', ')]
    head, claims, sig = t.split('.'); raw = unb64(sig); assert len(raw) == 64
    pub = ec.EllipticCurvePublicKey.from_encoded_point(ec.SECP256R1(), unb64(k))
    pub.verify(utils.encode_dss_signature(int.from_bytes(raw[:32], 'big'), int.from_bytes(raw[32:], 'big')), f'{head}.{claims}'.encode(), ec.ECDSA(hashes.SHA256()))
    return json.loads(unb64(head)), json.loads(unb64(claims)), k
