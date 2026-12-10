#!/usr/bin/env node
// Signs a release of the DirectAdmin plugin for the self-update (DA-15). Runs on the release manager's machine.
//
//   node tools/release.js X.Y.Z [--key primary | --key-file <pem>]
//
// Signs the package the release made (dist/X.Y.Z/sslplugin.tar.gz, built by tools/package.py from a clean
// checkout); plugin.conf inside it must say version=X.Y.Z and release_notes.txt must start with the X.Y.Z entry
// (it becomes the notes). Output in dist/X.Y.Z/:
//   release.json      format, product, version, released, notes, min_php, asset, size, sha256,
//                     files (path -> SHA-256, read back from the package itself)
//   release.json.sig  {"key": "<key name>", "sig": "<base64 Ed25519 signature of release.json's exact bytes>"}
//
// The release keys are the WHMCS module's (Q-05): ~/.tssggs-signing/<name>.pem, passphrase asked on the terminal.
// The product name is signed too, so a DirectAdmin release is never installed by the cPanel or Plesk plugin.
'use strict';
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { readPrivate } = require('./sign.js');

const PRODUCT = 'sslplugin-directadmin';
const ASSET = 'sslplugin.tar.gz'; // DirectAdmin names the plugin folder after the file, so it is always this
const NEEDED = ['plugin.conf', 'scripts/install.sh', 'scripts/update.sh', 'core/src/Autoload.php', 'bin/update.php'];
const root = path.resolve(__dirname, '..');
const fail = (text) => { console.error('ERROR: ' + text); process.exit(1); };
const option = (name) => { const i = process.argv.indexOf(name); return i > 0 ? process.argv[i + 1] : null; };

// the regular files of a tar.gz and their contents (ustar and GNU long names); anything else but folders stops it
function readTar(gz) {
  const tar = zlib.gunzipSync(gz);
  const files = {};
  let at = 0;
  let longName = null;
  while (at + 512 <= tar.length) {
    const head = tar.subarray(at, at + 512);
    if (head.every((b) => b === 0)) break;
    const field = (from, len) => head.subarray(from, from + len).toString('utf8').replace(/\0.*$/s, '');
    let name = field(0, 100);
    const prefix = field(345, 155);
    if (prefix && field(257, 5) === 'ustar') name = prefix + '/' + name;
    const size = parseInt(field(124, 12).trim() || '0', 8);
    const type = String.fromCharCode(head[156] || 48);
    const body = tar.subarray(at + 512, at + 512 + size);
    at += 512 + Math.ceil(size / 512) * 512;
    if (type === 'L') { longName = body.toString('utf8').replace(/\0.*$/s, ''); continue; }
    if (longName !== null) { name = longName; longName = null; }
    name = name.replace(/^\.\//, '');
    if (type === '5') continue;
    if (type !== '0') fail('the package holds something that is not a plain file: ' + name + ' (type ' + type + ')');
    files[name] = body;
  }
  return files;
}

(async () => {
  const version = process.argv[2] || '';
  if (!/^\d+\.\d+\.\d+(-[a-z0-9.]+)?$/.test(version)) fail('Usage: node tools/release.js X.Y.Z [--key primary | --key-file <pem>]');
  const out = path.join(root, 'dist', version);
  const pkg = path.join(out, ASSET);
  if (!fs.existsSync(pkg)) fail(pkg + ' not found: make the release first');
  const gz = fs.readFileSync(pkg);
  const contents = readTar(gz);

  const files = {};
  for (const [name, body] of Object.entries(contents)) {
    if (!/^[A-Za-z0-9._@+-]+(\/[A-Za-z0-9._@+-]+)*$/.test(name) || /(^|\/)\.\.?(\/|$)/.test(name)) fail('unsafe path in the package: ' + name);
    files[name] = crypto.createHash('sha256').update(body).digest('hex');
  }
  for (const needed of NEEDED) {
    if (!files[needed]) fail('the package has no ' + needed);
  }
  const inPackage = (contents['plugin.conf'].toString('utf8').match(/^version=(.+)$/m) || [])[1];
  if ((inPackage || '').trim() !== version) fail('plugin.conf in the package says ' + inPackage + ', not ' + version);

  const notesFile = fs.readFileSync(path.join(root, 'release_notes.txt'), 'utf8').replace(/\r\n/g, '\n');
  const entry = notesFile.split(/\n(?=\d+\.\d+\.\d+ )/).find((part) => part.startsWith(version + ' '));
  if (!entry) fail('release_notes.txt has no "' + version + ' (...)" entry');

  const manifest = {
    format: 1,
    product: PRODUCT,
    version,
    released: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    notes: entry.trim(),
    min_php: '8.1',
    asset: ASSET,
    size: gz.length,
    sha256: crypto.createHash('sha256').update(gz).digest('hex'),
    files,
  };
  const body = Buffer.from(JSON.stringify(manifest));
  fs.writeFileSync(path.join(out, 'release.json'), body);

  const keyFile = option('--key-file') || path.join(os.homedir(), '.tssggs-signing', (option('--key') || 'primary') + '.pem');
  const keyName = option('--key-file') ? 'test' : (option('--key') || 'primary');
  if (!fs.existsSync(keyFile)) fail('signing key ' + keyFile + ' not found');
  const key = await readPrivate(keyFile);
  const signature = crypto.sign(null, body, key);
  if (!crypto.verify(null, body, crypto.createPublicKey(key), signature)) fail('the signature does not verify');
  fs.writeFileSync(path.join(out, 'release.json.sig'), JSON.stringify({ key: keyName, sig: signature.toString('base64') }));

  console.log(ASSET + ' ' + version + ': ' + Object.keys(files).length + ' files, ' + gz.length + ' bytes');
  console.log('Signed with "' + keyName + '": dist/' + version + '/release.json, release.json.sig');
})();
