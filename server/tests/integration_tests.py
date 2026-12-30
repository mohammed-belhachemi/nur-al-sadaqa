#!/usr/bin/env python3
"""Live HTTP integration checks against a THROWAWAY copy + test DB.

Preconditions (see docs/SECURITY-CONTENT-TESTS.md for the exact recipe):
schema.sql imported, app_user_tokens.purpose ENUM reset to the pre-v17
pair, seeded, then migration-v17.sql imported (proves the additive
'api_session' widening on an old DB); seeded with: one scheduled+
published hafs ayah today, one warsh ayah scheduled tomorrow, one
approved-only ayah scheduled +2d, learning items (1 complete approved
hadith, 1 hadith w/o narrator, 1 lesson w/o source), stale donation
row. Point NUR_TEST_BASE at the test server. NEVER run against prod:
it registers/deletes test accounts and sends heartbeats.
"""
import json, urllib.request, urllib.error, http.cookiejar, datetime
import os, time
BASE=os.environ.get("NUR_TEST_BASE","http://127.0.0.1:8097")
RUN=str(int(time.time()))
res=[]
def check(n,ok,d=""):
    res.append(ok); print(("PASS" if ok else "FAIL"),n,("" if ok else str(d)[:220]))
def client():
    cj=http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
def req(op,path,method="GET",body=None,headers=None):
    data=json.dumps(body).encode() if body is not None else None
    r=urllib.request.Request(BASE+path,data=data,method=method,
        headers={"Content-Type":"application/json",**(headers or {})})
    try:
        with op.open(r,timeout=15) as resp:
            raw=resp.read().decode(); return resp.status,dict(resp.headers),raw
    except urllib.error.HTTPError as e:
        return e.code,dict(e.headers),e.read().decode()
def j(raw):
    try: return json.loads(raw)
    except: return {}
op=client(); today=datetime.date.today()
s,h,b=req(op,"/api/config.php"); d=j(b)
check("config disabled by default in v17.6 (410 endpoint_disabled)",
  s==410 and d.get("code")=="endpoint_disabled", (s,b))
s,h,b=req(op,"/api/version.php"); d=j(b)
check("version 17.6.0 + forced false + changelog defaults + default update URL",
  s==200 and d.get("app_version")=="17.6.0" and d.get("forced") is False
  and bool(d.get("changelog",{}).get("ar")) and bool(d.get("changelog",{}).get("en"))
  and bool(d.get("changelog",{}).get("fr"))
  and d.get("update_url")=="https://nuralsadaqa.com/download/nuralsadaqa.apk", b)
for _ep in ["announcements","daily-images","feature-request","hijri-override","learn","mosques","reminders"]:
    s,_,b=req(op,f"/api/{_ep}.php")
    check(f"disabled endpoint 410: {_ep}", s==410 and j(b).get("code")=="endpoint_disabled",(s,b))
s,_,b=req(op,f"/api/daily-ayah.php?date={today}"); d=j(b)
check("daily-ayah today = scheduled+published hafs",
  s==200 and d["ayah"]["edition"]=="hafs" and d["ayah"]["status"]=="published", b)
s,_,b=req(op,f"/api/daily-ayah.php?date={today+datetime.timedelta(days=1)}")
check("daily-ayah tomorrow warsh -> 404 no fallback", s==404 and j(b).get("ayah") is None, (s,b))
s,_,b=req(op,f"/api/daily-ayah.php?date={today+datetime.timedelta(days=2)}")
check("daily-ayah approved-not-published -> 404", s==404, (s,b))
# learn.php is disabled by default in v17.6 (checked above); its
# approved-only SQL gate is covered statically in backend_tests.py.
s,_,b=req(op,"/api/download.php?info=1"); d=j(b)
check("download info version 17, apk absent honest",
  d.get("version")=="17.6.0" and d.get("available") is False and d.get("sha256")=="", b)
s,_,b=req(op,"/api/stats.php"); d=j(b)
check("stats available, downloads+accounts only, apk 17.6",
  d.get("available") is True and set(d["stats"].keys())=={"downloads","accounts"}
  and d["apk"]["version"]=="17.6.0", b)
s,_,b=req(op,"/api/stats.php","POST",{"action":"heartbeat","opt_in":True,"install_id":"testinstall123456","platform":"android"})
check("heartbeat removed -> 410, nothing counted", s==410 and j(b).get("code")=="endpoint_disabled",(s,b))
# auth flow
s,h,b=req(op,"/api/auth.php?action=csrf"); csrf=j(b)["csrf_token"]
check("auth csrf issued + cookie httponly", bool(csrf) and "HttpOnly" in str(h.get("Set-Cookie","")), h.get("Set-Cookie"))
s,_,b=req(op,"/api/auth.php","POST",{"action":"register","email":f"t1-{RUN}@example.com","password":"correct horse battery 9","display_name":"Tester"})
check("register without CSRF -> 419", s==419,(s,b))
s,_,b=req(op,"/api/auth.php","POST",{"action":"register","csrf_token":csrf,"email":f"t1-{RUN}@example.com","password":"correct horse battery 9","display_name":"Tester"})
d=j(b); check("register ok + user", s==201 and d["user"]["email"]==f"t1-{RUN}@example.com",(s,b))
csrf=d["csrf_token"]
s,_,b=req(op,"/api/progress.php","POST",{"action":"save","csrf_token":csrf,"progress":{"khatma":3},"base_revision":0})
check("progress save rev1", s==200 and j(b).get("revision")==1,(s,b))
s,_,b=req(op,"/api/progress.php","POST",{"action":"save","csrf_token":csrf,"progress":{"khatma":9},"base_revision":0})
check("progress stale base -> 409 with doc", s==409 and j(b)["progress"]["khatma"]==3,(s,b))
s,_,b=req(op,"/api/progress.php","POST",{"action":"save","csrf_token":csrf,"progress":{"khatma":9},"base_revision":1})
check("progress merge retry rev2", s==200 and j(b).get("revision")==2,(s,b))
# second user IDOR: own progress empty
op2=client(); s,_,b=req(op2,"/api/auth.php?action=csrf"); c2=j(b)["csrf_token"]
s,_,b=req(op2,"/api/auth.php","POST",{"action":"register","csrf_token":c2,"email":f"t2-{RUN}@example.com","password":"another strong pass 7"})
check("register user2", s==201,(s,b))
s,_,b=req(op2,"/api/progress.php")
check("progress IDOR: user2 sees own empty doc", j(b).get("progress") is None,b)
s,_,b=req(op2,"/api/auth.php","POST",{"action":"login","csrf_token":j(b).get("csrf_token",""),"email":f"t1-{RUN}@example.com","password":"wrong wrong wrong"})
check("login wrong -> 401 + error_ar", s==401 and bool(j(b).get("error_ar")),(s,b))
# forgot generic
s,_,b=req(op2,"/api/auth.php?action=csrf"); c2=j(b)["csrf_token"]
s,_,b1=req(op2,"/api/auth.php","POST",{"action":"forgot-password","csrf_token":c2,"email":"nobody@example.com"})
s,_,b=req(op2,"/api/auth.php?action=csrf"); c2=j(b)["csrf_token"]
s2,_,b2=req(op2,"/api/auth.php","POST",{"action":"forgot-password","csrf_token":c2,"email":f"t1-{RUN}@example.com"})
check("forgot generic identical", j(b1).get("note")==j(b2).get("note") and s==200,(b1,b2))
# native Android bearer flow (WebView file:// => Origin "null", no cookie)
import re
opN=client()
s,h,b=req(opN,"/api/auth.php","POST",
  {"action":"register","client":"android","email":f"t3-{RUN}@example.com",
   "password":"native strong pass 3","display_name":"Native"},
  headers={"Origin":"null"})
d=j(b); tok=d.get("api_token","")
exp_ok=False
try:
    exp=datetime.datetime.fromisoformat(d["api_token_expires_at"].replace("Z","+00:00"))
    exp_ok=179 <= (exp-datetime.datetime.now(datetime.timezone.utc)).days <= 180
except Exception: pass
check("android register null-origin no CSRF -> 201 + 64hex token + ~180d expiry + ACAO null + Allow-Credentials (shipped app fetches credentials:include)",
  s==201 and re.fullmatch(r"[a-f0-9]{64}",tok or "") and exp_ok
  and h.get("Access-Control-Allow-Origin")=="null"
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h,b))
s,h,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null","Authorization":f"Bearer {tok}"})
check("me bearer null-origin -> user + ACAO null, Allow-Credentials",
  s==200 and j(b)["user"]["email"]==f"t3-{RUN}@example.com"
  and h.get("Access-Control-Allow-Origin")=="null"
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h,b))
s,h,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null"})
check("me null-origin without authorization -> 200 user null, ACAO null + Allow-Credentials (launch check, shipped app)",
  s==200 and j(b).get("user") is None and h.get("Access-Control-Allow-Origin")=="null"
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h,b))
s,h,b=req(client(),"/api/auth.php","POST",{"action":"forgot-password","email":"nobody@example.com"},
  headers={"Origin":"null"})
check("forgot null-origin (native gate, no CSRF/cookie) -> 200 generic + ACAO null + Allow-Credentials",
  s==200 and bool(j(b).get("note")) and h.get("Access-Control-Allow-Origin")=="null"
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h,b))
s,h,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null","Authorization":"Bearer "+"0"*64})
check("me invalid bearer -> 401", s==401 and bool(j(b).get("error_ar")),(s,b))
s,h,b=req(client(),"/api/progress.php","POST",
  {"action":"save","progress":{"khatma":7},"base_revision":0},
  headers={"Origin":"null","Authorization":f"Bearer {tok}"})
check("progress save bearer, no CSRF -> rev1", s==200 and j(b).get("revision")==1,(s,b))
s,h,b=req(client(),"/api/progress.php",headers={"Origin":"null","Authorization":f"Bearer {tok}"})
check("progress get bearer -> saved doc", s==200 and j(b)["progress"]["khatma"]==7,(s,b))
s,h,b=req(client(),"/api/progress.php","OPTIONS",headers={"Origin":"null",
  "Access-Control-Request-Method":"POST","Access-Control-Request-Headers":"authorization, content-type"})
check("preflight null+authorization -> 204 ACAO null + Authorization allowed + Allow-Credentials",
  s==204 and h.get("Access-Control-Allow-Origin")=="null"
  and "Authorization" in h.get("Access-Control-Allow-Headers","")
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h))
s,h,b=req(client(),"/api/progress.php","OPTIONS",headers={"Origin":"null",
  "Access-Control-Request-Method":"POST","Access-Control-Request-Headers":"content-type"})
check("preflight null without authorization (progress) -> 403, no ACAO",
  s==403 and "Access-Control-Allow-Origin" not in h,(s,h))
s,h,b=req(client(),"/api/auth.php","OPTIONS",headers={"Origin":"null",
  "Access-Control-Request-Method":"POST","Access-Control-Request-Headers":"content-type"})
check("preflight null auth.php (native login, no token yet) -> 204 ACAO null + Allow-Credentials",
  s==204 and h.get("Access-Control-Allow-Origin")=="null"
  and h.get("Access-Control-Allow-Credentials")=="true",(s,h))
s,h,b=req(client(),"/api/auth.php","POST",
  {"action":"login","client":"android","email":f"t3-{RUN}@example.com","password":"native strong pass 3"},
  headers={"Origin":"null"})
tok2=j(b).get("api_token","")
check("android login null-origin -> fresh token + ACAO null",
  s==200 and re.fullmatch(r"[a-f0-9]{64}",tok2 or "") and tok2!=tok
  and h.get("Access-Control-Allow-Origin")=="null",(s,b))
s,h,b=req(client(),"/api/auth.php","POST",
  {"action":"register","client":"android","email":f"evil-{RUN}@example.com","password":"native strong pass 9"},
  headers={"Origin":"https://evil.example"})
check("web-origin claiming client android still needs CSRF -> 419, no ACAO",
  s==419 and "Access-Control-Allow-Origin" not in h,(s,h,b))
s,h,b=req(op,"/api/auth.php?action=me",headers={"Authorization":"Bearer "+"f"*64})
check("bearer request ignores valid session cookie (invalid bearer + user1 cookie -> 401)",
  s==401,(s,b))
s,h,b=req(client(),"/api/auth.php","POST",{"action":"logout"},
  headers={"Origin":"null","Authorization":f"Bearer {tok2}"})
check("logout bearer -> ok", s==200 and j(b).get("ok") is True,(s,b))
s,_,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null","Authorization":f"Bearer {tok}"})
check("logout revokes ALL api_session tokens (first token me -> 401)", s==401,(s,b))
s,_,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null","Authorization":f"Bearer {tok2}"})
check("logout revokes presented token (me -> 401)", s==401,(s,b))
s,h,b=req(client(),"/api/auth.php","POST",
  {"action":"register","client":"android","email":f"t4-{RUN}@example.com","password":"native strong pass 4"},
  headers={"Origin":"null"})
tok4=j(b).get("api_token","")
check("android register user4 for delete-account bearer", s==201 and bool(tok4),(s,b))
s,h,b=req(client(),"/api/auth.php","POST",
  {"action":"delete-account","confirm_delete":True,"password":"native strong pass 4"},
  headers={"Origin":"null","Authorization":f"Bearer {tok4}"})
check("delete-account bearer, no CSRF -> ok", s==200 and j(b).get("ok") is True,(s,b))
s,_,b=req(client(),"/api/auth.php?action=me",headers={"Origin":"null","Authorization":f"Bearer {tok4}"})
check("after bearer delete-account me -> 401 (token revoked)", s==401,(s,b))
# delete account user1
s,_,b=req(op,"/api/auth.php?action=me"); csrf=j(b)["csrf_token"]
s,_,b=req(op,"/api/auth.php","POST",{"action":"delete-account","csrf_token":csrf,"confirm_delete":True,"password":"correct horse battery 9"})
check("delete-account ok", s==200 and j(b).get("ok") is True,(s,b))
s,_,b=req(op,"/api/progress.php")
check("after delete progress 401", s==401,(s,b))
# admin unauth + login page
op3=client()
class NoRedir(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None
op3=urllib.request.build_opener(NoRedir,urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
s,h,b=req(op3,"/admin/index.php")
check("admin unauth redirects to login", s in (301,302,303) and "login.php" in h.get("Location",""),(s,h.get("Location")))
s,h,b=req(op3,"/admin/login.php")
check("admin login noindex + CSP script self",
  "noindex" in b and "script-src 'self'" in h.get("Content-Security-Policy",""),h.get("Content-Security-Policy"))
s,h,b=req(op3,"/api/community.php")
check("community disabled 403", s==403,(s,b))
print(f"\n{sum(res)}/{len(res)} integration passed")
raise SystemExit(0 if all(res) else 1)
