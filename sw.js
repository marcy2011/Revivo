const MEDIA_CACHE_PREFIX = 'revivo-media-cache-';
const MEDIA_CACHE_NAME = MEDIA_CACHE_PREFIX + 'v4';
const MEDIA_CACHE_MAX_ENTRIES = 60;
const MEDIA_CACHE_MAX_ITEM_BYTES = 20 * 1024 * 1024;
const NETWORK_MAX_CONCURRENCY = 3;
const NETWORK_MAX_ATTEMPTS = 3;
const RETRY_STATUSES = [429, 503];

const SIGNED_SAFETY_MS = 120000;
const SIGNED_NEGATIVE_MS = 60000;
const SIGNED_RESOLVE_TIMEOUT_MS = 8000;
const SIGNED_MAX_ENTRIES = 200;

const inflight = new Map();
const signedSources = new Map();
const signedJobs = new Map();
const fetchWaiters = [];
let activeFetches = 0;

function isMediaRequest(url) {
  return url.searchParams.get('action') === 'get_media';
}

function mediaCacheKey(url) {
  const key = new URL(url.href);
  key.searchParams.delete('auth_token');
  key.searchParams.delete('cb');
  return key.href;
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function discardBody(response) {
  try {
    if (response && response.body) response.body.cancel();
  } catch (e) {
  }
}

function acquireFetchSlot() {
  return new Promise((resolve) => {
    if (activeFetches < NETWORK_MAX_CONCURRENCY) {
      activeFetches++;
      resolve();
    } else {
      fetchWaiters.push(resolve);
    }
  });
}

function releaseFetchSlot() {
  const next = fetchWaiters.shift();
  if (next) {
    next();
  } else {
    activeFetches--;
  }
}

self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    try {
      const names = await caches.keys();
      await Promise.all(
        names
          .filter((name) => name.startsWith(MEDIA_CACHE_PREFIX) && name !== MEDIA_CACHE_NAME)
          .map((name) => caches.delete(name))
      );
    } catch (e) {
    }
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  let url;
  try {
    url = new URL(request.url);
  } catch (e) {
    return;
  }

  if (!isMediaRequest(url)) return;

  event.respondWith(handleMediaRequest(request, url));
});


function buildNetworkRequest(request, keepRange) {
  const headers = new Headers(request.headers);
  if (!keepRange) {
    headers.delete('range');
    headers.delete('if-range');
  }
  headers.delete('if-none-match');
  headers.delete('if-modified-since');

  return new Request(request.url, {
    method: 'GET',
    headers,
    credentials: request.credentials,
    mode: request.mode === 'navigate' ? 'same-origin' : request.mode,
    redirect: 'follow',
  });
}

function retryDelayMs(response, attempt) {
  const retryAfter = response ? parseInt(response.headers.get('Retry-After') || '', 10) : NaN;
  if (!isNaN(retryAfter) && retryAfter >= 0) {
    return Math.min(retryAfter, 5) * 1000;
  }
  return 700 * attempt * attempt;
}

async function snapshotFailure(response) {
  let body = null;
  if ([101, 204, 205, 304].indexOf(response.status) === -1) {
    try {
      body = await response.arrayBuffer();
    } catch (e) {
      body = null;
    }
  }
  return {
    ok: false,
    status: response.status,
    statusText: response.statusText,
    headers: response.headers,
    body,
  };
}

function responseFromFailure(result) {
  if (result.networkError) {
    const detail = String((result.networkError && result.networkError.message) || result.networkError)
      .replace(/[^\x20-\x7E]/g, '')
      .slice(0, 160);
    return new Response(null, {
      status: 504,
      statusText: 'Gateway Timeout',
      headers: { 'X-Media-Error': 'network_error', 'X-Media-Detail': detail },
    });
  }
  if (result.passthrough) {
    return result.passthrough;
  }
  return new Response(result.body, {
    status: result.status,
    statusText: result.statusText,
    headers: result.headers,
  });
}

async function stripLeadingBlankLines(blob, type) {
  if (!blob || !/^(image|audio|video)\//i.test(type || '')) return blob;
  const head = new Uint8Array(await blob.slice(0, 8).arrayBuffer());
  let n = 0;
  while (n < head.length && (head[n] === 10 || head[n] === 13)) n++;
  return n ? blob.slice(n, blob.size, blob.type) : blob;
}

async function proxyFetch(request, stream) {
  for (let attempt = 1; attempt <= NETWORK_MAX_ATTEMPTS; attempt++) {
    let delayMs = 0;
    await acquireFetchSlot();
    try {
      const response = await fetch(buildNetworkRequest(request, stream));

      if (response.type === 'opaque') {
        return { ok: false, passthrough: response };
      }

      if (response.status === 200 || (stream && response.status === 206)) {
        if (stream) {
          return { ok: true, response };
        }
        const blob = await stripLeadingBlankLines(await response.blob(), response.headers.get('content-type'));
        return { ok: true, blob, headers: response.headers };
      }

      const mediaError = response.headers.get('X-Media-Error');
      const retryable = RETRY_STATUSES.indexOf(response.status) !== -1 && (mediaError === 'busy' || response.status === 429);

      if (attempt === NETWORK_MAX_ATTEMPTS || !retryable) {
        return await snapshotFailure(response);
      }

      delayMs = retryDelayMs(response, attempt);
    } catch (e) {
      if (attempt === NETWORK_MAX_ATTEMPTS) {
        return { ok: false, networkError: e };
      }
      delayMs = retryDelayMs(null, attempt);
    } finally {
      releaseFetchSlot();
    }
    await sleep(delayMs);
  }
  return { ok: false, networkError: new Error('retry esauriti') };
}


function pruneSignedSources() {
  while (signedSources.size > SIGNED_MAX_ENTRIES) {
    signedSources.delete(signedSources.keys().next().value);
  }
}

function resolveSource(request, url, force) {
  const key = mediaCacheKey(url);

  if (!force) {
    const memo = signedSources.get(key);
    if (memo && Date.now() < memo.validUntil) return Promise.resolve(memo);
  }

  let job = signedJobs.get(key);
  if (job) return job;

  job = (async () => {
    const api = new URL(url.href);
    api.searchParams.set('action', 'get_media_url');
    api.searchParams.delete('cb');

    const headers = new Headers();
    const auth = request.headers.get('authorization');
    if (auth) headers.set('Authorization', auth);

    const ctl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const timer = ctl ? setTimeout(() => ctl.abort(), SIGNED_RESOLVE_TIMEOUT_MS) : null;

    try {
      const res = await fetch(api.href, {
        credentials: 'same-origin',
        headers,
        cache: 'no-store',
        signal: ctl ? ctl.signal : undefined,
      });
      if (!res.ok) return null;

      const data = await res.json();
      if (!data || !data.success) return null;

      const size = Number.isFinite(data.size) && data.size > 0 ? data.size : null;
      const contentType = typeof data.content_type === 'string' && data.content_type ? data.content_type : null;
      const now = Date.now();

      let src;
      if (data.direct && typeof data.url === 'string' && data.url) {
        const ttl = (Number(data.expires_in) > 0 ? Number(data.expires_in) * 1000 : 600000);
        src = {
          direct: true,
          url: data.url,
          size,
          contentType,
          validUntil: now + Math.max(0, ttl - SIGNED_SAFETY_MS),
        };
      } else {
        src = { direct: false, url: null, size, contentType, validUntil: now + SIGNED_NEGATIVE_MS };
      }

      signedSources.set(key, src);
      pruneSignedSources();
      return src;
    } catch (e) {
      return null;
    } finally {
      if (timer) clearTimeout(timer);
    }
  })().finally(() => {
    signedJobs.delete(key);
  });

  signedJobs.set(key, job);
  return job;
}

function totalSizeOf(response) {
  const contentRange = response.headers.get('content-range');
  if (contentRange) {
    const m = /\/(\d+)\s*$/.exec(contentRange);
    if (m) return parseInt(m[1], 10);
  }
  if (response.status === 200) {
    const len = parseInt(response.headers.get('content-length') || '', 10);
    if (!isNaN(len)) return len;
  }
  return null;
}

function directResponseUsable(response, rangeHeader) {
  if (!response.ok) return false;

  if (rangeHeader && response.status === 206 && !response.headers.get('content-range')) return false;
  return true;
}

function fetchDirect(src, rangeHeader) {
  const headers = new Headers();
  if (rangeHeader) headers.set('Range', rangeHeader);
  return fetch(src.url, {
    method: 'GET',
    mode: 'cors',
    credentials: 'omit',
    redirect: 'follow',
    headers,
  });
}

async function tryDirect(request, url, src, rangeHeader) {
  let current = src;
  for (let i = 0; i < 2; i++) {
    let response;
    try {
      response = await fetchDirect(current, rangeHeader);
    } catch (e) {
      return null;
    }

    if (directResponseUsable(response, rangeHeader)) {
      return { response, src: current };
    }

    const expired = response.status === 403 && i === 0;
    discardBody(response);
    if (!expired) return null;

    const fresh = await resolveSource(request, url, true);
    if (!fresh || !fresh.direct) return null;
    current = fresh;
  }
  return null;
}

async function probeSize(request, url, src) {
  const d = await tryDirect(request, url, src, 'bytes=0-0');
  if (!d) return { usable: false, size: null };
  const total = totalSizeOf(d.response);
  discardBody(d.response);
  if (total !== null) d.src.size = total;
  return { usable: true, size: total };
}

function toStreamResponse(response, src) {
  const headers = new Headers();
  ['content-length', 'content-range', 'accept-ranges', 'etag', 'last-modified'].forEach((name) => {
    const value = response.headers.get(name);
    if (value) headers.set(name, value);
  });
  const type = (src && src.contentType) || response.headers.get('content-type') || 'application/octet-stream';
  headers.set('Content-Type', type);
  if (!headers.has('accept-ranges')) headers.set('Accept-Ranges', 'bytes');
  return new Response(response.body, {
    status: response.status,
    statusText: response.statusText,
    headers,
  });
}


function cleanStoredHeaders(headers) {
  const out = new Headers(headers);
  out.delete('content-encoding');
  out.delete('content-length');
  return out;
}

async function trimCache(cache, maxEntries) {
  const keys = await cache.keys();
  const extra = keys.length - maxEntries;
  for (let i = 0; i < extra; i++) {
    await cache.delete(keys[i]);
  }
}

async function storeInCache(cache, key, blob, headers) {
  if (!cache || !blob || blob.size > MEDIA_CACHE_MAX_ITEM_BYTES) return;
  try {
    await cache.put(
      key,
      new Response(blob, { status: 200, headers: cleanStoredHeaders(headers) })
    );
    await trimCache(cache, MEDIA_CACHE_MAX_ENTRIES);
  } catch (e) {
    try {
      await trimCache(cache, Math.floor(MEDIA_CACHE_MAX_ENTRIES / 2));
    } catch (e2) {
    }
  }
}


async function downloadSmall(request, url, src) {
  if (src && src.direct) {
    const d = await tryDirect(request, url, src, null);
    if (d) {
      try {
        const blob = await d.response.blob();
        const headers = new Headers();
        headers.set('Content-Type', d.src.contentType || d.response.headers.get('content-type') || 'application/octet-stream');
        return { ok: true, blob, headers };
      } catch (e) {
      }
    }
  }
  return proxyFetch(request, false);
}

function getSmallMedia(request, url, key, cache, src) {
  let job = inflight.get(key);
  if (job) return job;

  job = (async () => {
    const result = await downloadSmall(request, url, src);
    if (result.ok) {
      await storeInCache(cache, key, result.blob, result.headers);
    }
    return result;
  })().finally(() => {
    inflight.delete(key);
  });

  inflight.set(key, job);
  return job;
}

async function serveSmall(request, url, key, cache, src, rangeHeader) {
  const result = await getSmallMedia(request, url, key, cache, src);
  if (!result.ok) {
    return responseFromFailure(result);
  }
  return serveBlob(result.blob, cleanStoredHeaders(result.headers), rangeHeader);
}

async function serveLarge(request, url, src, rangeHeader) {
  if (src && src.direct) {
    const d = await tryDirect(request, url, src, rangeHeader);
    if (d) return toStreamResponse(d.response, d.src);
  }
  const result = await proxyFetch(request, true);
  if (!result.ok) return responseFromFailure(result);
  return result.response;
}

async function serveUnknownViaProxy(request, key, cache, rangeHeader) {
  const result = await proxyFetch(request, true);
  if (!result.ok) return responseFromFailure(result);

  if (rangeHeader) return result.response;

  const total = totalSizeOf(result.response);
  if (total === null || total > MEDIA_CACHE_MAX_ITEM_BYTES) return result.response;

  const blob = await stripLeadingBlankLines(await result.response.blob(), result.response.headers.get('content-type'));
  await storeInCache(cache, key, blob, result.response.headers);
  return serveBlob(blob, cleanStoredHeaders(result.response.headers), rangeHeader);
}

async function handleMediaRequest(request, url) {
  const key = mediaCacheKey(url);
  const rangeHeader = request.headers.get('range');

  let cache = null;
  try {
    cache = await caches.open(MEDIA_CACHE_NAME);
  } catch (e) {
    cache = null;
  }

  if (cache) {
    try {
      const hit = await cache.match(key);
      if (hit) {
        const headers = cleanStoredHeaders(hit.headers);
        const blob = await hit.blob();
        return serveBlob(blob, headers, rangeHeader);
      }
    } catch (e) {
    }
  }


  if (inflight.has(key)) {
    return serveSmall(request, url, key, cache, null, rangeHeader);
  }

  let src = await resolveSource(request, url, false);
  let size = src && src.size !== null ? src.size : null;

  if (size === null && src && src.direct) {
    const probe = await probeSize(request, url, src);
    if (probe.usable) {
      size = probe.size;
    } else {
      src = Object.assign({}, src, { direct: false });
    }
  }

  if (size === null) {
    return serveUnknownViaProxy(request, key, cache, rangeHeader);
  }

  if (size <= MEDIA_CACHE_MAX_ITEM_BYTES) {
    return serveSmall(request, url, key, cache, src, rangeHeader);
  }

  return serveLarge(request, url, src, rangeHeader);
}

function serveBlob(blob, headers, rangeHeader) {
  const totalSize = blob.size;
  const out = new Headers(headers);
  out.set('Accept-Ranges', 'bytes');

  const match = rangeHeader ? /^bytes=(\d*)-(\d*)$/.exec(rangeHeader.trim()) : null;

  if (!match) {
    out.set('Content-Length', String(totalSize));
    return new Response(blob, { status: 200, headers: out });
  }

  let start;
  let end;
  if (match[1] === '' && match[2] !== '') {
    const suffixLength = parseInt(match[2], 10);
    start = Math.max(0, totalSize - suffixLength);
    end = totalSize - 1;
  } else {
    start = match[1] === '' ? 0 : parseInt(match[1], 10);
    end = match[2] === '' ? totalSize - 1 : parseInt(match[2], 10);
  }

  if (isNaN(start) || isNaN(end) || start > end || start >= totalSize) {
    return new Response(null, {
      status: 416,
      headers: { 'Content-Range': 'bytes */' + totalSize },
    });
  }

  end = Math.min(end, totalSize - 1);
  out.set('Content-Range', 'bytes ' + start + '-' + end + '/' + totalSize);
  out.set('Content-Length', String(end - start + 1));

  return new Response(blob.slice(start, end + 1), {
    status: 206,
    statusText: 'Partial Content',
    headers: out,
  });
}
