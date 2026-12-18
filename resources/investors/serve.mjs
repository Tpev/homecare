import { readFile, realpath } from 'node:fs/promises';
import { createServer } from 'node:http';
import { extname, join, relative } from 'node:path';

const port = Number(process.argv[2] ?? 8731);
if (!Number.isInteger(port) || port < 0 || port > 65535) {
    throw new Error('Expected a port from 0 to 65535.');
}

const host = '127.0.0.1';
const hosts = new Set();
const preview = import.meta.dirname;
const publicDir = join(preview, '../../public');
const types = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.woff': 'font/woff',
    '.jpg': 'image/jpeg',
    '.webp': 'image/webp',
    '.svg': 'image/svg+xml',
};

function asset(path) {
    if (path === '/') return join(preview, 'index.html');
    if (/^\/(?:app|model|founder|content|room|ui|overview)$/.test(path)) {
        return join(preview, path.slice(1) + '.js');
    }
    if (/^\/(?:(?:app|model|founder|content|room|ui|overview)\.js|(?:styles|overview)\.css)$/.test(path)) {
        return join(preview, path.slice(1));
    }
    if (/^\/fonts\/(?:Inter|SourceSerif4)-Variable\.woff$/.test(path)
        || /^\/images\/marketing\/(?:[\w-]+\/)*[\w-]+\.(?:jpg|webp|svg)$/.test(path)) {
        return join(publicDir, path.slice(1));
    }
}

const server = createServer(async (req, res) => {
    res.setHeader('Cache-Control', 'no-store');
    res.setHeader('X-Robots-Tag', 'noindex, nofollow');
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://i.ytimg.com/vi_webp/_nve3ZnFsGM/; frame-src https://www.youtube-nocookie.com/embed/_nve3ZnFsGM; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

    if (!hosts.has(req.headers.host)) return res.writeHead(403).end();
    if (!['GET', 'HEAD'].includes(req.method)) return res.writeHead(405, { Allow: 'GET, HEAD' }).end();

    // Match the raw path before any URL normalization. Reject symlinks, too.
    const file = asset(req.url.split('?', 1)[0]);
    try {
        if (!file || relative(file, await realpath(file))) return res.writeHead(404).end();
        const body = await readFile(file);
        res.writeHead(200, { 'Content-Type': types[extname(file)], 'Content-Length': body.length }).end(body);
    } catch {
        res.writeHead(404).end();
    }
});

server.listen(port, host, () => {
    const address = server.address();
    hosts.add(`${host}:${address.port}`);
    hosts.add(`localhost:${address.port}`);
    console.log(`LoLo investor room at http://${host}:${address.port}/`);
});
