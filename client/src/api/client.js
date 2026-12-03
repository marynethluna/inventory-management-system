import { publishDataChange } from '../utils/dataSync';

const BASE = import.meta.env.VITE_API_URL || '/api';
const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);
const TOKEN_STORAGE_KEY = 'school-inventory-auth-token';
const DATA_MUTATION_PREFIXES = [
  '/items',
  '/transactions',
  '/borrows',
  '/categories',
  '/places',
  '/reports',
  '/users',
  '/settings',
  '/dashboard/notifications',
  '/auth/profile',
];

/**
 * Authentication transport
 * ------------------------
 * The sessionStorage token is scoped to this browser tab, keeping tab logins
 * independent while allowing a reload in the same tab to retain its login.
 */
let memoryToken = window.sessionStorage.getItem(TOKEN_STORAGE_KEY);

export function setMemoryToken(token) {
  memoryToken = token || null;
  if (memoryToken) {
    window.sessionStorage.setItem(TOKEN_STORAGE_KEY, memoryToken);
  } else {
    window.sessionStorage.removeItem(TOKEN_STORAGE_KEY);
  }
}

export function getMemoryToken() {
  return memoryToken;
}

let unauthorizedHandler = null;
export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = handler;
}

function isDataMutation(path, method) {
  return !SAFE_METHODS.has(method)
    && DATA_MUTATION_PREFIXES.some((prefix) => path === prefix || path.startsWith(`${prefix}/`));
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

  const response = await fetch(url.toString(), {
    method: requestMethod,
    credentials: 'omit',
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
      setMemoryToken(null);
      if (unauthorizedHandler) unauthorizedHandler();
    }
    const error = new Error(data?.message || `Request failed with status ${response.status}.`);
    error.status = response.status;
    error.details = data?.details || data?.errors;
    throw error;
  }

  if (isDataMutation(path, requestMethod)) publishDataChange();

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
