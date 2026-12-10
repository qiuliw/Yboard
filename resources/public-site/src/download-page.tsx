import { useEffect } from 'react';
import { useQueries } from '@tanstack/react-query';
import { Link, useLocation } from '@tanstack/react-router';
import {
  IconArrowUpRight,
  IconBrandAndroid,
  IconBrandApple,
  IconBrandUbuntu,
  IconBrandWindows,
  IconDownload
} from '@tabler/icons-react';
import { Card } from '@/components/ui/card';
import { siteConfig } from '@/config/site';
import { siteMessages, type SiteLocale } from './locales';
import { PublicSite } from './public-site';

const platforms = [
  { id: 'windows', name: 'Windows x64', platform: 'windows', icon: IconBrandWindows },
  { id: 'windows-arm64', name: 'Windows ARM64', platform: 'windows', arch: 'arm64', icon: IconBrandWindows },
  { id: 'macos', name: 'macOS', platform: 'macos', icon: IconBrandApple },
  { id: 'macos-arm64', name: 'macOS Apple Silicon', platform: 'macos', arch: 'arm64', icon: IconBrandApple },
  { id: 'android', name: 'Android', platform: 'android', icon: IconBrandAndroid },
  { id: 'linux', name: 'Linux', platform: 'linux', icon: IconBrandUbuntu }
] as const;

async function loadRelease(target: (typeof platforms)[number], signal: AbortSignal) {
  const query = new URLSearchParams({ platform: target.platform });
  if ('arch' in target) query.set('arch', target.arch);
  const response = await fetch(`/api/v1/check-update?${query}`, {
    signal: AbortSignal.any([signal, AbortSignal.timeout(6000)])
  });
  if (!response.ok) throw new Error('Release lookup failed');
  const { latest_version: version, download_url: url } = await response.json();
  if (typeof version !== 'string' || typeof url !== 'string') throw new Error('Invalid release');
  if (!url.trim()) return null;

  const link = new URL(url, window.location.origin);
  if (!['https:', 'http:'].includes(link.protocol)) throw new Error('Invalid download URL');
  return { version: version.trim(), url: link.href };
}

function ClientDownloads({
  locale,
  search
}: {
  locale: SiteLocale;
  search: { lang?: SiteLocale };
}) {
  const { common, home, download: copy } = siteMessages[locale];
  const hash = useLocation({ select: (location) => location.hash });
  const releases = useQueries({
    queries: platforms.map((target) => ({
      queryKey: ['client-release', target.id],
      queryFn: ({ signal }) => loadRelease(target, signal),
      retry: false
    }))
  });
  const downloads = platforms.flatMap((platform, index) => {
    const release = releases[index].data;
    return release ? [{ ...platform, release }] : [];
  });
  const loading = releases.some(({ isPending, isFetching }) => isPending || isFetching);
  const hasTarget = downloads.some(({ id }) => id === hash);

  useEffect(() => {
    if (hasTarget) document.getElementById(hash)?.scrollIntoView();
  }, [hash, hasTarget]);

  return (
    <>
      <section className='download-intro'>
        <div className='landing-shell'>
          <nav className='download-breadcrumb' aria-label={copy.breadcrumb}>
            <Link to='/' search={search}>
              {common.home}
            </Link>
            <span aria-hidden='true'>/</span>
            <span aria-current='page'>{common.downloads}</span>
          </nav>
          <h1>{common.downloads}</h1>
          <p>{copy.description}</p>
          {downloads.length > 0 && (
            <nav className='download-platform-nav' aria-label={copy.platformNav}>
              {downloads.map(({ id, name }) => (
                <a key={id} href={`#${id}`}>
                  {name}
                </a>
              ))}
            </nav>
          )}
        </div>
      </section>
      <section className='download-section' aria-label={copy.installers}>
        <div className='landing-shell'>
          {downloads.length > 0 ? (
            <div className='download-grid'>
              {downloads.map(({ id, name, icon: PlatformIcon, release }) => (
                <Card className='download-card' id={id} key={id}>
                  <div className='download-card-title'>
                    <span className='feature-icon'>
                      <PlatformIcon aria-hidden='true' />
                    </span>
                    <h2>{name}</h2>
                  </div>
                  <p className='download-status'>{`${siteConfig.name} ${release.version}`}</p>
                  <a
                    href={release.url}
                    className='button button-primary'
                    aria-label={copy.actionLabel.replace('{platform}', name)}
                  >
                    {home.hero.download} <IconDownload aria-hidden='true' />
                  </a>
                </Card>
              ))}
            </div>
          ) : (
            <p className='download-status' role='status'>
              {loading ? copy.loading : copy.empty}
            </p>
          )}
          <div className='download-help'>
            <div>
              <h2>{copy.helpTitle}</h2>
              <p>{copy.helpText}</p>
            </div>
            <Link className='text-link' to='/' search={search} hash='faq'>
              {common.faq} <IconArrowUpRight aria-hidden='true' />
            </Link>
          </div>
        </div>
      </section>
    </>
  );
}

export default function DownloadPage({ locale }: { locale: SiteLocale }) {
  return (
    <PublicSite locale={locale} page='/download'>
      {(search) => (
        <ClientDownloads locale={locale} search={search} />
      )}
    </PublicSite>
  );
}
