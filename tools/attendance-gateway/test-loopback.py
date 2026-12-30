"""Offline HTTP fixture: gateway -> mocked Hikvision Digest + mocked BluePOS.
No real hardware, secrets, external endpoints, or biometric data.
"""
import datetime
import http.server
import json
import pathlib
import subprocess
import tempfile
import threading
import time

DEVICE = "01ARZ3NDEKTSV4RRFFQ69G5FAV"
TOKEN = "a" * 64
events = {}
fail_upload = True
punch_time = datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(seconds=30)
punch = {"major": 5, "minor": 75, "serialNo": 301, "employeeNoString": "0007", "time": punch_time.isoformat(timespec="seconds"), "attendanceStatus": "checkIn"}

class Fixture(http.server.BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def response(self, code, data, kind="application/json"):
        body = json.dumps(data).encode() if kind == "application/json" else data.encode()
        self.send_response(code)
        self.send_header("Content-Type",kind)
        self.send_header("Content-Length",str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def digest(self):
        if self.headers.get("Authorization", "").startswith("Digest "):
            return True
        self.send_response(401)
        self.send_header("WWW-Authenticate",'Digest realm="fixture", nonce="testnonce123", algorithm=MD5, qop="auth"')
        self.send_header("Content-Length","0")
        self.end_headers()
        return False

    def do_GET(self):
        if self.path.endswith("/configuration"):
            assert self.headers.get("Authorization")==f"Bearer {TOKEN}"
            self.response(200,{"host":"127.0.0.1","port":self.server.server_port,"protocol":"http","username":"fixture","password":"fixture-password"})
            return
        if self.path=="/ISAPI/System/deviceInfo" and self.digest():
            self.response(200,"<DeviceInfo><model>Fixture ISAPI</model><serialNumber>FIXTURE-001</serialNumber></DeviceInfo>","application/xml")

    def do_POST(self):
        global fail_upload
        raw=self.rfile.read(int(self.headers.get("Content-Length",0)))
        if self.path.startswith("/ISAPI/AccessControl/AcsEvent"):
            if self.digest():
                body=json.loads(raw)
                assert body["AcsEventCond"]["major"]==5
                self.response(200,{"AcsEvent":{"responseStatusStrg":"OK","totalMatches":2,"InfoList":[punch,{**punch,"minor":76,"serialNo":302}]}})
            return
        body=json.loads(raw)
        assert self.headers.get("Authorization")==f"Bearer {TOKEN}"
        if self.path.endswith("/heartbeat"):
            assert body["connection_ok"] is True and body["serial"]=="FIXTURE-001"
            self.response(200,{"ok":True,"connection_ok":True})
        elif self.path.endswith("/events"):
            assert len(body["events"])==1
            if fail_upload:
                self.response(503,{"error":"fixture unavailable"})
                return
            new=0
            for row in body["events"]:
                assert row["employee_device_id"]=="0007" and row["direction"]=="in"
                if row["event_key"] not in events:
                    events[row["event_key"]]=row
                    new+=1
            self.response(200,{"inserted":new,"duplicates":len(body["events"])-new,"unmapped":0})

server=http.server.ThreadingHTTPServer(("127.0.0.1",0),Fixture)
threading.Thread(target=server.serve_forever,daemon=True).start()
try:
    with tempfile.TemporaryDirectory(prefix="bluepos-attendance-fixture-") as folder:
        config=pathlib.Path(folder)/"config.json"
        start=(datetime.datetime.now(datetime.timezone.utc)-datetime.timedelta(minutes=2)).isoformat(timespec="seconds")
        config.write_text(json.dumps({"server_url":f"http://127.0.0.1:{server.server_port}","device_ulid":DEVICE,"gateway_token":TOKEN,"host":"127.0.0.1","port":server.server_port,"protocol":"http","username":"fixture","password":"fixture-password","start_at":start}))
        cmd=["php",str(pathlib.Path(__file__).with_name("sync.php")),str(config),"--once"]
        cursor=pathlib.Path(str(config)+".cursor.json")
        first=subprocess.run(cmd,capture_output=True,text=True,timeout=30)
        assert first.returncode==1 and "cursor retained" in first.stdout, first.stdout+first.stderr
        initial=json.loads(cursor.read_text())
        assert initial["cursor"]==initial["initial_start"]
        fail_upload=False
        second=subprocess.run(cmd,capture_output=True,text=True,timeout=30)
        assert second.returncode==0 and "Recorded: 1" in second.stdout, second.stdout+second.stderr
        assert len(events)==1 and json.loads(cursor.read_text())["cursor"]>initial["cursor"]
        time.sleep(1.1)
        third=subprocess.run(cmd,capture_output=True,text=True,timeout=30)
        assert third.returncode==0 and "duplicate: 1" in third.stdout, third.stdout+third.stderr
        assert all(TOKEN not in x.stdout+x.stderr and "fixture-password" not in x.stdout+x.stderr for x in [first,second,third])
        print("Gateway loopback PASS: Digest, HTTP rejection/retry, cursor, deduplication and secret-safe output.")
        managed=pathlib.Path(folder)/"managed.json"
        managed.write_text(json.dumps({"server_url":f"http://127.0.0.1:{server.server_port}","device_ulid":DEVICE,"gateway_token":TOKEN,"managed_configuration":True,"start_at":start}))
        result=subprocess.run(["php",str(pathlib.Path(__file__).with_name("sync.php")),str(managed),"--once"],capture_output=True,text=True,timeout=30)
        assert result.returncode==0 and "duplicate: 1" in result.stdout,result.stdout+result.stderr
        assert "fixture-password" not in managed.read_text() and "fixture-password" not in result.stdout+result.stderr
        client=pathlib.Path(__file__).resolve().parents[2]/"backend/app/Attendance/LocalHikvisionClient.php"
        # Verify the production cURL client's actual Digest exchange, fixed read paths and JSON body.
        inline = r' require $argv[1]; $c=new App\Attendance\LocalHikvisionClient(); $cred=["username"=>"fixture","password"=>"fixture-password"]; $info=$c->read($argv[2],$cred,"/ISAPI/System/deviceInfo"); $events=$c->read($argv[2],$cred,"/ISAPI/AccessControl/AcsEvent?format=json",["AcsEventCond"=>["major"=>5]]); if(!str_contains($info["raw"],"FIXTURE-001")||$events["json"]["AcsEvent"]["totalMatches"]!==2)exit(1); echo "Local UI cURL Digest transport PASS"; '
        direct=subprocess.run(["php","-r",inline,str(client),f"http://127.0.0.1:{server.server_port}"],capture_output=True,text=True,timeout=30)
        assert direct.returncode==0 and "PASS" in direct.stdout,direct.stdout+direct.stderr
        print("Managed gateway and local UI Digest transport PASS.")
finally:
    server.shutdown()
