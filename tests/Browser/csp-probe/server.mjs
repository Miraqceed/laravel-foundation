// CSP の確認用の静かなサーバー。どの応答にも厳しい CSP（インラインのスクリプトと nonce のない style を許さない）を付ける
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join, normalize } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('.', import.meta.url));
const port = Number(process.env.PORT ?? 8130);
const types = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8' };
export const POLICY = "default-src 'none'; script-src 'self'; style-src 'self' 'nonce-probe'; connect-src 'self'; base-uri 'none'; object-src 'none'";

createServer(async (req, res) => {
    const path = normalize(new URL(req.url, 'http://x').pathname).replace(/^\/+/, '') || 'index.html';
    try {
        const body = await readFile(join(root, path));
        res.writeHead(200, { 'Content-Type': types[extname(path)] ?? 'application/octet-stream', 'Content-Security-Policy': POLICY, 'X-Content-Type-Options': 'nosniff' });
        res.end(body);
    } catch {
        res.writeHead(404, { 'Content-Security-Policy': POLICY });
        res.end('not found');
    }
}).listen(port, '127.0.0.1');
