const BASE = import.meta.env.VITE_API_URL || '/api';
const API_ORIGIN = new URL(BASE, window.location.origin).origin;
const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

/**
 * Authentication transport
 * ------------------------
 * First-party SPA authentication uses Laravel's HttpOnly session cookie.
 * In-memory bearer tokens remain available for stateless API clients.
 */
let memoryToken = null;

export function setMemoryToken(token) {
  memoryToken = token || null;
}

export function getMemoryToken() {
  return memoryToken;
}

let unauthorizedHandler = null;
export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = handler;
}

function getXsrfToken() {
  const cookie = document.cookie
    .split(';')
    .map((value) => value.trim())
    .find((value) => value.startsWith('XSRF-TOKEN='));

  return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : null;
}

async function initializeCsrfProtection() {
  const response = await fetch(new URL('/sanctum/csrf-cookie', API_ORIGIN), {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  });

  if (!response.ok) {
    throw new Error('Unable to initialize secure session protection.');
  }

  const token = getXsrfToken();
  if (!token) {
    throw new Error('The secure session token cookie was not set.');
  }

  return token;
}

async function request(path, { method = 'GET', body, params, signal } = {}) {
  const url = new URL(`${BASE}${path}`, window.location.origin);
  if (params) {
    Object.entries(params).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== '') {
        url.searchParams.set(key, String(value));
      }
    });
  }

  const requestMethod = method.toUpperCase();
  const headers = { Accept: 'application/json' };
  if (body !== undefined && body !== null && !(body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  if (memoryToken) headers.Authorization = `Bearer ${memoryToken}`;
  if (!SAFE_METHODS.has(requestMethod)) {
    headers['X-XSRF-TOKEN'] = await initializeCsrfProtection();
  }

  const response = await fetch(url.toString(), {
    method: requestMethod,
    credentials: 'include',
    headers,
    body: body instanceof FormData ? body : (body ? JSON.stringify(body) : undefined),
    signal,
  });

  let data = null;
  try {
    data = await response.json();
  } catch {
    data = null;
  }

  if (!response.ok) {
    if (response.status === 401) {
      memoryToken = null;
      if (unauthorizedHandler) unauthorizedHandler();
    }
    const error = new Error(data?.message || `Request failed with status ${response.status}.`);
    error.status = response.status;
    error.details = data?.details || data?.errors;
    throw error;
  }

  return data;
}

export const api = {
  get: (path, params) => request(path, { params }),
  post: (path, body) => request(path, { method: 'POST', body }),
  postForm: (path, formData) => request(path, { method: 'POST', body: formData }),
  patch: (path, body) => request(path, { method: 'PATCH', body }),
  put: (path, body) => request(path, { method: 'PUT', body }),
  delete: (path) => request(path, { method: 'DELETE' }),
};

export default api;
