import { useCallback, useEffect, useRef, useState } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import api from '../api/client';
import { useDataSync } from '../utils/dataSync';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';

function useMediaQuery(query) {
  const [matches, setMatches] = useState(() => (typeof window !== 'undefined' ? window.matchMedia(query).matches : false));
  useEffect(() => {
    const media = window.matchMedia(query);
    const handler = (event) => setMatches(event.matches);
    setMatches(media.matches);
    media.addEventListener('change', handler);
    return () => media.removeEventListener('change', handler);
  }, [query]);
  return matches;
}

/**
 * Application shell.
 *
 * Desktop: the sidebar is collapsed to a slim rail by default. Hover expansion
 *          overlays the page; pinning reserves space and shifts the content.
 * Mobile:  a slide-over drawer driven by the header menu button.
 */
export function Layout() {
  const location = useLocation();
  const isDesktop = useMediaQuery('(min-width: 1024px)');
  const canHover = useMediaQuery('(hover: hover) and (pointer: fine)');
  const [pinned, setPinned] = useState(false);
  const [mobileOpen, setMobileOpen] = useState(false);
  const [hovered, setHovered] = useState(false);
  // True right after the toggle button collapsed the rail: hover reveal is
  // suppressed until the pointer actually leaves the sidebar, so the click
  // result cannot be undone by the pointer still resting on the sidebar.
  const [hoverSuppressed, setHoverSuppressed] = useState(false);
  const [notifications, setNotifications] = useState({
    lowStock: [],
    outOfStock: [],
    overdueBorrows: [],
    total: 0,
    unreadTotal: 0,
  });
  const hideTimer = useRef(null);

  const loadNotifications = useCallback(async () => {
    try {
      const data = await api.get('/dashboard/notifications');
      setNotifications(data);
    } catch {
      /* non-critical */
    }
  }, []);

  useDataSync(loadNotifications);

  const markNotificationRead = useCallback(async (type, id) => {
    const collectionByType = {
      low_stock: 'lowStock',
      out_of_stock: 'outOfStock',
      overdue_borrow: 'overdueBorrows',
    };
    const collection = collectionByType[type];
    if (!collection) {
      throw new Error('Unsupported notification type.');
    }

    await api.post('/dashboard/notifications/read', { type, id });
    setNotifications((current) => {
      const notification = current[collection]?.find((entry) => String(entry.id) === String(id));
      if (!notification || notification.isRead) return current;

      return {
        ...current,
        [collection]: current[collection].map((entry) => (
          String(entry.id) === String(id) ? { ...entry, isRead: true } : entry
        )),
        unreadTotal: Math.max(0, (current.unreadTotal || 0) - 1),
      };
    });
  }, []);

  const markAllNotificationsRead = useCallback(async () => {
    await api.post('/dashboard/notifications/read-all');
    setNotifications((current) => ({
      ...current,
      lowStock: current.lowStock.map((entry) => ({ ...entry, isRead: true })),
      outOfStock: current.outOfStock.map((entry) => ({ ...entry, isRead: true })),
      overdueBorrows: current.overdueBorrows.map((entry) => ({ ...entry, isRead: true })),
      unreadTotal: 0,
    }));
  }, []);

  useEffect(() => {
    loadNotifications();
  }, [loadNotifications, location.pathname]);

  useEffect(() => {
    const interval = setInterval(loadNotifications, 60000);
    return () => clearInterval(interval);
  }, [loadNotifications]);

  useEffect(() => {
    setMobileOpen(false);
    setHovered(false);
    setHoverSuppressed(false);
  }, [location.pathname]);

  useEffect(() => {
    const handleKey = (event) => {
      if (event.key === 'Escape') setMobileOpen(false);
    };
    document.addEventListener('keydown', handleKey);
    return () => document.removeEventListener('keydown', handleKey);
  }, []);

  /**
   * The header button is a real toggle: it acts on what is *visible*.
   *  - collapsed  -> click 1 expands (and pins, so it stays open)
   *  - expanded   -> click 2 collapses (unpins + clears hover)
   * Hover-reveal never blocks the button, because `hoverSuppressed` is set
   * when collapsing so the resting pointer cannot immediately re-open it.
   */
  const handleMenuClick = () => {
    if (!isDesktop) {
      setMobileOpen((current) => !current);
      return;
    }
    const isVisible = pinned || hovered;
    if (isVisible) {
      setPinned(false);
      setHovered(false);
      setHoverSuppressed(true);
    } else {
      setPinned(true);
      setHoverSuppressed(false);
    }
  };

  const revealSidebar = () => {
    if (!isDesktop || !canHover || hoverSuppressed) return;
    if (hideTimer.current) clearTimeout(hideTimer.current);
    setHovered(true);
  };

  const scheduleHide = () => {
    if (!isDesktop) return;
    // Leaving the sidebar always clears the suppression flag so hover works again.
    setHoverSuppressed(false);
    if (hideTimer.current) clearTimeout(hideTimer.current);
    if (pinned || !canHover) {
      setHovered(false);
      return;
    }
    hideTimer.current = setTimeout(() => setHovered(false), 100);
  };

  const sidebarOpen = isDesktop ? pinned || hovered : mobileOpen;
  const contentShifted = isDesktop && pinned;

  return (
    <div
      className={[
        'app-shell',
        sidebarOpen ? 'sidebar-open' : 'sidebar-closed',
        contentShifted ? 'content-shifted' : '',
        pinned && isDesktop ? 'sidebar-pinned' : '',
      ]
        .filter(Boolean)
        .join(' ')}
    >
      {isDesktop && canHover && !pinned && !hoverSuppressed && (
        <div className="sidebar-hotzone" onMouseMove={revealSidebar} aria-hidden="true" />
      )}

      <Sidebar
        open={sidebarOpen}
        pinned={pinned}
        isMobile={!isDesktop}
        onClose={() => {
          if (isDesktop) {
            setPinned(false);
            setHovered(false);
            setHoverSuppressed(true);
          } else {
            setMobileOpen(false);
          }
        }}
        onReveal={revealSidebar}
        onHide={scheduleHide}
        onTogglePin={() => setPinned((current) => !current)}
      />

      <div className="main-area">
        <Topbar
          onMenuClick={handleMenuClick}
          pinned={pinned && isDesktop}
          notifications={notifications}
          onRefreshNotifications={loadNotifications}
          onMarkNotificationRead={markNotificationRead}
          onMarkAllNotificationsRead={markAllNotificationsRead}
        />
        <main className="content" onMouseEnter={scheduleHide} onFocus={scheduleHide} aria-live="polite">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
