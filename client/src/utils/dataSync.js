import { useEffect, useRef } from 'react';

const CHANNEL_NAME = 'school-inventory-data';
const STORAGE_KEY = 'school-inventory-data-change';
const listeners = new Set();
const channel = typeof window !== 'undefined' && 'BroadcastChannel' in window
  ? new BroadcastChannel(CHANNEL_NAME)
  : null;

function notifyListeners() {
  listeners.forEach((listener) => listener());
}

if (channel) {
  channel.addEventListener('message', (event) => {
    if (event.data?.type === 'data-changed') notifyListeners();
  });
} else if (typeof window !== 'undefined') {
  window.addEventListener('storage', (event) => {
    if (event.key === STORAGE_KEY) notifyListeners();
  });
}

export function publishDataChange() {
  if (channel) {
    channel.postMessage({ type: 'data-changed' });
    return;
  }

  try {
    window.localStorage.setItem(STORAGE_KEY, `${Date.now()}-${Math.random()}`);
  } catch (error) {
    console.error('Unable to notify other tabs about an application data update.', error);
  }
}

export function subscribeToDataChanges(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function useDataSync(onDataChange) {
  const callbackRef = useRef(onDataChange);
  callbackRef.current = onDataChange;

  useEffect(() => subscribeToDataChanges(() => callbackRef.current()), []);
}
