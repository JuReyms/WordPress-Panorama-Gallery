#!/usr/bin/env node
// Signature Ed25519 des zips publiés, vérifiée par l'extension avant toute mise à jour (includes/updater.php).
//
//   node bin/sign.mjs --keygen          crée la clé privée (une seule fois) et affiche la clé publique
//   node bin/sign.mjs --public          affiche la clé publique de la clé existante
//   node bin/sign.mjs <fichier.zip>     écrit <fichier.zip>.sig (signature en base64)
//
// La clé privée vit hors de tout dépôt : $LFG_RELEASE_KEY, sinon ~/.lfg-release/lfg-release-ed25519.pem.
// Ne jamais la commiter ni la copier sur un serveur. La perdre oblige à publier une version
// avec une nouvelle clé publique, installée à la main une fois.
import { createPrivateKey, createPublicKey, generateKeyPairSync, sign } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';

const keyPath = process.env.LFG_RELEASE_KEY || join(homedir(), '.lfg-release', 'lfg-release-ed25519.pem');
const fail = (message) => { console.error('Erreur : ' + message); process.exit(1); };
// Clé publique brute (32 octets) en base64 : la forme attendue par sodium_crypto_sign_verify_detached().
const publicRaw = (privateKey) => createPublicKey(privateKey).export({ format: 'der', type: 'spki' }).subarray(-32).toString('base64');

const arg = process.argv[2];
if (arg === '--keygen') {
	if (existsSync(keyPath)) fail(`une clé existe déjà : ${keyPath}`);
	mkdirSync(dirname(keyPath), { recursive: true });
	const { privateKey } = generateKeyPairSync('ed25519');
	writeFileSync(keyPath, privateKey.export({ format: 'pem', type: 'pkcs8' }), { mode: 0o600 });
	console.log(`Clé privée créée : ${keyPath}`);
	console.log(`Clé publique : ${publicRaw(privateKey)}`);
	process.exit(0);
}
if (!existsSync(keyPath)) fail(`clé privée introuvable : ${keyPath} (node bin/sign.mjs --keygen pour la créer)`);
const privateKey = createPrivateKey(readFileSync(keyPath));
if (arg === '--public') {
	console.log(publicRaw(privateKey));
	process.exit(0);
}
if (!arg || !existsSync(arg)) fail('donner le chemin du zip à signer');
writeFileSync(arg + '.sig', sign(null, readFileSync(arg), privateKey).toString('base64') + '\n');
console.log(`Signature : ${arg}.sig`);
