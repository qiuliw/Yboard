import { useEffect } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import {
  Outlet,
  RouterProvider,
  createRootRoute,
  createRoute,
  createRouter,
  useSearch
} from '@tanstack/react-router';
import DownloadPage from './download-page';
import LandingPage from './landing-page';
import { browserSiteLocale, siteMessages, validateLocaleSearch } from './locales';
import './base.css';

function useSiteLocale(page: 'home' | 'download') {
  const { lang } = useSearch({ strict: false, select: validateLocaleSearch });
  const locale = lang ?? browserSiteLocale(navigator.languages.join(','));

  useEffect(() => {
    document.documentElement.lang = locale;
    document.title = siteMessages[locale][page].meta.title;
  }, [locale, page]);

  return locale;
}

function Home() {
  return <LandingPage locale={useSiteLocale('home')} />;
}

function Downloads() {
  return <DownloadPage locale={useSiteLocale('download')} />;
}

const root = createRootRoute({ component: Outlet });
const home = createRoute({
  getParentRoute: () => root,
  path: '/',
  validateSearch: validateLocaleSearch,
  component: Home
});
const download = createRoute({
  getParentRoute: () => root,
  path: '/download',
  validateSearch: validateLocaleSearch,
  component: Downloads
});

const router = createRouter({ routeTree: root.addChildren([home, download]) });

declare module '@tanstack/react-router' {
  interface Register {
    router: typeof router;
  }
}

createRoot(document.getElementById('public-site')!).render(
  <QueryClientProvider client={new QueryClient()}>
    <RouterProvider router={router} />
  </QueryClientProvider>
);
