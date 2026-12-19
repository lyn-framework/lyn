// Which columns the admin console shows: shownCols() of AdminPanel's page, run on its own
const src = require('node:fs').readFileSync(0, 'utf8');
const fn = src.match(/^function shownCols\([\s\S]*?^}/m);
if (!fn) throw new Error('shownCols() not found in the page');
const shownCols = new Function(fn[0] + '; return shownCols;')();
const row = { id: 1, email: 'a@b.c', password: 'x', password_hash: 'x', remember_token: 'x', api_token: 'x', totp_secret: 'x', hash: 'kept', tokens_used: 3 };
process.stdout.write(JSON.stringify([shownCols({ columns: [] }, row), shownCols({ columns: ['api_token'] }, row)]));
