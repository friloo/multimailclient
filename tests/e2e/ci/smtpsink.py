"""SMTP-Empfänger für die Browser-Tests: nimmt jede Mail an und legt sie als .eml in einem Ordner ab.
Aufruf: python3 smtpsink.py <ordner> [port]   (Standard-Port 2525, nur 127.0.0.1)"""
import os
import socketserver
import sys
import time

OUT = sys.argv[1]
PORT = int(sys.argv[2]) if len(sys.argv) > 2 else 2525
os.makedirs(OUT, exist_ok=True)


class Handler(socketserver.StreamRequestHandler):
    def reply(self, s):
        self.wfile.write((s + "\r\n").encode())

    def handle(self):
        self.reply("220 sink ESMTP")
        rcpt = []
        while True:
            line = self.rfile.readline()
            if not line:
                return
            cmd = line.decode(errors="replace").strip()
            u = cmd.upper()
            if u.startswith("EHLO"):
                self.wfile.write(b"250-sink\r\n250-AUTH PLAIN LOGIN\r\n250 8BITMIME\r\n")
            elif u.startswith("HELO"):
                self.reply("250 sink")
            elif u.startswith("AUTH PLAIN"):
                if len(cmd.split()) == 2:
                    self.reply("334 ")
                    self.rfile.readline()
                self.reply("235 ok")
            elif u.startswith("AUTH LOGIN"):
                self.reply("334 VXNlcm5hbWU6")
                self.rfile.readline()
                self.reply("334 UGFzc3dvcmQ6")
                self.rfile.readline()
                self.reply("235 ok")
            elif u.startswith("MAIL FROM"):
                rcpt = []
                self.reply("250 ok")
            elif u.startswith("RCPT TO"):
                rcpt.append(cmd[8:])
                self.reply("250 ok")
            elif u == "DATA":
                self.reply("354 go")
                data = []
                while True:
                    chunk = self.rfile.readline()
                    if chunk in (b".\r\n", b".\n") or not chunk:
                        break
                    data.append(chunk)
                with open(os.path.join(OUT, "%f.eml" % time.time()), "wb") as f:
                    f.write(("X-Rcpt: %s\r\n" % ",".join(rcpt)).encode())
                    f.writelines(data)
                self.reply("250 queued")
            elif u == "QUIT":
                self.reply("221 bye")
                return
            else:
                self.reply("250 ok")


socketserver.ThreadingTCPServer.allow_reuse_address = True
socketserver.ThreadingTCPServer(("127.0.0.1", PORT), Handler).serve_forever()
