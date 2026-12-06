// Isolated handset pilot API. The Keycloak exchange is real and only the registered
// synthetic subject can obtain a session for the staging checkout approval service.
import { createHash } from "node:crypto";
import express from "express";
import { createRemoteJWKSet, jwtVerify } from "jose";
import { registerShopSignInPilot } from "./shop-signin-pilot.ts";

const issuer = process.env.FORUS_SHOP_PILOT_ISSUER;
const mobileId = "forus-shop-pilot-mobile";
const allowed = new Set((process.env.FORUS_SHOP_PILOT_SUBJECTS ?? "").split(","));
const callback = "forusconnectstaging://oauth/callback";
const keys = createRemoteJWKSet(new URL(issuer + "/protocol/openid-connect/certs"));
const sessions = new Map();
const hash = token => createHash("sha256").update(token).digest("hex");
const app = express().disable("x-powered-by").use(express.json({limit:"8kb"}));

function getProfile(req) {
  const token = req.get("authorization")?.match(/^Bearer ([A-Za-z0-9_.-]+)$/)?.[1];
  if (!token) return null;
  const key = hash(token);
  const session = sessions.get(key);
  if (!session || session.expires <= Date.now()) {
    sessions.delete(key);
    return null;
  }
  return session.profile;
}
app.get("/api/health", (_req, res) => res.json({ok:true}));
app.post("/api/oauth/mobile", async (req, res) => {
  res.set("Cache-Control", "no-store");
  const {code,code_verifier,redirect_uri} = req.body ?? {};
  if (typeof code !== "string" || code.length > 2048 || typeof code_verifier !== "string" ||
      !/^[a-zA-Z0-9._~-]{43,128}$/.test(code_verifier) || redirect_uri !== callback) {
    return res.status(400).json({error:"This sign-in request is invalid."});
  }
  try {
    const tokenResponse = await fetch(issuer + "/protocol/openid-connect/token", {
      method:"POST", redirect:"error", signal:AbortSignal.timeout(10000),
      body:new URLSearchParams({client_id:mobileId,grant_type:"authorization_code",code,code_verifier,redirect_uri}),
    });
    if (!tokenResponse.ok) return res.status(401).json({error:"Start a fresh FORUS sign-in."});
    const response = await tokenResponse.json();
    const {payload} = await jwtVerify(response.id_token, keys, {issuer,audience:mobileId,algorithms:["RS256"]});
    if (!allowed.has(payload.sub) || typeof payload.email !== "string" || payload.email_verified !== true) {
      return res.status(403).json({error:"Use your approved FORUS Staging pilot account."});
    }
    const profile = {id:1,openId:payload.sub,email:payload.email,
      name:typeof payload.name === "string" ? payload.name : payload.email,loginMethod:"keycloak"};
    const session = (await import("node:crypto")).randomBytes(32).toString("base64url");
    for (const [key,value] of sessions) if (value.expires <= Date.now()) sessions.delete(key);
    if (sessions.size >= 100) return res.sendStatus(429);
    sessions.set(hash(session), {profile,expires:Date.now()+15*60*1000});
    return res.json({app_session_id:session,user:profile});
  } catch {
    return res.status(502).json({error:"Could not verify your FORUS sign-in."});
  }
});
app.get("/api/auth/me", (req,res) => res.set("Cache-Control","no-store").json({user:getProfile(req)}));
app.post("/api/auth/logout", (req,res) => {
  const token = req.get("authorization")?.match(/^Bearer ([A-Za-z0-9_.-]+)$/)?.[1];
  if (token) sessions.delete(hash(token));
  return res.sendStatus(204);
});
registerShopSignInPilot(app, async req => {
  const profile = getProfile(req);
  return profile ? {sub:profile.openId,email:profile.email,name:profile.name} : null;
});
app.listen(Number(process.env.PORT || "8080"), "0.0.0.0");
