import json
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import predict_one  # Загружает модель и scaler в RAM 1 раз при запуске!

HOST = "127.0.0.1"
PORT = 8765

class MLHandler(BaseHTTPRequestHandler):
    def do_POST(self):
        content_length = int(self.headers.get('Content-Length', 0))
        body = self.rfile.read(content_length).decode('utf-8')
        try:
            data = json.loads(body)
            if isinstance(data, list):
                result = [predict_one.predict(item) for item in data]
            else:
                result = predict_one.predict(data)

            response = json.dumps(result, ensure_ascii=False).encode('utf-8')
            self.send_response(200)
            self.send_header('Content-Type', 'application/json; charset=utf-8')
            self.end_headers()
            self.wfile.write(response)
        except Exception as e:
            err = json.dumps({"error": str(e)}).encode('utf-8')
            self.send_response(500)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(err)

    def log_message(self, format, *args):
        pass

if __name__ == "__main__":
    print(f"ML Server started on http://{HOST}:{PORT} (model loaded in RAM)")
    server = ThreadingHTTPServer((HOST, PORT), MLHandler)
    server.serve_forever()