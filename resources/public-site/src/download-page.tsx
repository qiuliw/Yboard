import { useEffect } from 'react';
import { useQueries } from '@tanstack/react-query';
import { Link, useLocation } from '@tanstack/react-router';
import {
  IconArrowUpRight,
  IconBrandAndroid,
  IconBrandApple,
  IconBrandUbuntu,
  IconBrandWindows,
  IconChevronDown,
  IconDownload
} from '@tabler/icons-react';
import { Card } from '@/components/ui/card';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu';
import { siteConfig } from '@/config/site';
import { siteMessages, type SiteLocale } from './locales';
import { PublicSite } from './public-site';

const platforms = [
  { id: 'windows', name: 'Windows', icon: IconBrandWindows },
  { id: 'macos', name: 'macOS', icon: IconBrandApple },
  { id: 'android', name: 'Android', icon: IconBrandAndroid },
  { id: 'linux', name: 'Linux', icon: IconBrandUbuntu }
] as const;

const targets = [
  { id: 'windows', label: 'x64', platform: 'windows' },
  { id: 'windows-arm64', label: 'ARM64', platform: 'windows', arch: 'arm64' },
  { id: 'macos-arm64', label: 'appleSilicon', platform: 'macos', arch: 'arm64' },
  { id: 'macos', label: 'Intel', platform: 'macos' },
  { id: 'android', label: 'ARM64', platform: 'android' },
  { id: 'linux', label: '', platform: 'linux' }
] as const;

async function loadRelease(target: (typeof targets)[number], signal: AbortSignal) {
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
    queries: targets.map((target) => ({
      queryKey: ['client-release', target.id],
      queryFn: ({ signal }) => loadRelease(target, signal),
      retry: false
    }))
  });
  const downloads = platforms.flatMap((platform) => {
    const options = targets.flatMap((target, index) => {
      const release = releases[index].data;
      if (target.platform !== platform.id || !release) return [];
      const label = target.label === 'appleSilicon' ? copy.appleSilicon : target.label;
      return [{ id: target.id, label, ...release }];
    });
    return options.length > 0 ? [{ ...platform, options }] : [];
  });
  const loading = releases.some(({ isPending, isFetching }) => isPending || isFetching);
  const scrollTarget = downloads.find(({ id, options }) => id === hash || options.some((option) => option.id === hash))?.id;

  useEffect(() => {
    if (scrollTarget) document.getElementById(scrollTarget)?.scrollIntoView();
  }, [scrollTarget]);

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
              {downloads.map(({ id, name, icon: PlatformIcon, options }) => (
                <Card className='download-card' id={id} key={id}>
                  <div className='download-card-title'>
                    <span className='feature-icon'>
                      <PlatformIcon aria-hidden='true' />
                    </span>
                    <h2>{name}</h2>
                  </div>
                  <p className='download-status'>
                    {[siteConfig.name, options.length === 1 ? options[0].label : '',
                      options.every(({ version }) => version === options[0].version) ? options[0].version : '']
                      .filter(Boolean).join(' · ')}
                  </p>
                  {options.length > 1 ? (
                    <DropdownMenu>
                      <DropdownMenuTrigger className='button button-primary' aria-label={copy.chooseArchitecture.replace('{platform}', name)}>
                        {home.hero.download} <IconChevronDown aria-hidden='true' />
                      </DropdownMenuTrigger>
                      <DropdownMenuContent className='download-architecture-menu'>
                        {options.map(({ id, label, url, version }) => (
                          <DropdownMenuItem key={id} className='download-architecture-option' render={<a href={url} />}>
                            {label} <span>{version}</span>
                          </DropdownMenuItem>
                        ))}
                      </DropdownMenuContent>
                    </DropdownMenu>
                  ) : (
                    <a href={options[0].url} className='button button-primary' aria-label={copy.actionLabel.replace('{platform}', name)}>
                      {home.hero.download} <IconDownload aria-hidden='true' />
                    </a>
                  )}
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
