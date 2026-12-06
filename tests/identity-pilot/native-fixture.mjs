import express from 'express';
import {createServer} from 'node:https';
import {readFileSync} from 'node:fs';
import {registerShopSignInPilot} from './shop-signin-pilot.ts';
const app = express().use(express.json());
// The browser fixture uses a disposable authenticated account supplied by the harness.
registerShopSignInPilot(app, async req => req.get('authorization') === 'Bearer ' + process.env.SYNTHETIC_MEMBER
  ? {sub:process.env.PILOT_SUB, email:'desktop@example.test', name:'Pilot Shopper'} : null);
createServer({cert:readFileSync('/tmp/cert.pem'),key:readFileSync('/tmp/key.pem')}, app).listen(443, '0.0.0.0');
