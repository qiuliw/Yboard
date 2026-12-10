import { useRef, type ReactNode } from 'react';
import { Link, useSearch } from '@tanstack/react-router';
import { IconArrowUpRight, IconCheck, IconGlobe, IconMenu2 } from '@tabler/icons-react';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu';
import { siteConfig } from '@/config/site';
import {
  localeLabels,
  siteLocales,
  siteMessages,
  validateLocaleSearch,
  type SiteLocale
} from './locales';
import iconUrl from './assets/brand-icon.png';
import logoUrl from './assets/brand-logo.png';
import './landing.css';

type PublicPath = '/' | '/download';
type LocaleSearch = ReturnType<typeof validateLocaleSearch>;

export function BrandMark({ small = false }: { small?: boolean }) {
  return (
    <span className={small ? 'brand-mark brand-mark-small' : 'brand-mark'} aria-hidden='true'>
      <img src={iconUrl} alt='' width={256} height={256} />
    </span>
  );
}

function BrandLink({
  locale,
  search,
  small = false
}: {
  locale: SiteLocale;
  search: LocaleSearch;
  small?: boolean;
}) {
  return (
    <Link
      to='/'
      search={search}
      className='brand-lockup'
      aria-label={siteMessages[locale].common.brandHome}
    >
      <img
        className={small ? 'brand-logo brand-logo-small' : 'brand-logo'}
        src={logoUrl}
        alt='米粒AI加速器'
        width={485}
        height={110}
      />
    </Link>
  );
}

function LanguageMenu({
  locale,
  page,
  choice
}: {
  locale: SiteLocale;
  page: PublicPath;
  choice: SiteLocale | undefined;
}) {
  const copy = siteMessages[locale].common;
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        className='site-language-trigger'
        aria-label={`${copy.language} · ${localeLabels[locale]}`}
      >
        <IconGlobe aria-hidden='true' />
        <span lang={locale}>{localeLabels[locale]}</span>
      </DropdownMenuTrigger>
      <DropdownMenuContent className='site-language-menu' align='end'>
        {siteLocales.map((lang) => (
          <DropdownMenuItem
            key={lang}
            className='site-language-option'
            render={
              <Link
                to={page}
                search={{ lang }}
                hash={true}
                resetScroll={false}
                lang={lang}
                hrefLang={lang}
              />
            }
          >
            {localeLabels[lang]} {lang === choice && <IconCheck aria-hidden='true' />}
          </DropdownMenuItem>
        ))}
        <DropdownMenuItem
          className='site-language-option'
          render={<Link to={page} search={{}} hash={true} resetScroll={false} />}
        >
          {copy.browserLanguage} {!choice && <IconCheck aria-hidden='true' />}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

function SiteHeader({
  locale,
  page,
  search
}: {
  locale: SiteLocale;
  page: PublicPath;
  search: LocaleSearch;
}) {
  const copy = siteMessages[locale].common;
  const searchSuffix = search.lang ? `?lang=${search.lang}` : '';
  const menu = useRef<HTMLDetailsElement>(null);
  function closeMenu() {
    menu.current?.removeAttribute('open');
  }

  return (
    <header className='site-header'>
      <div className='landing-shell nav-shell'>
        <BrandLink locale={locale} search={search} />
        <nav className='desktop-nav' aria-label={copy.mainNav}>
          <Link
            className='download-nav-link'
            to='/download'
            search={search}
            activeOptions={{ exact: true, includeSearch: false }}
          >
            {copy.downloads}
          </Link>
          <Link to='/' search={search} hash='scenes'>
            {copy.scenes}
          </Link>
          <Link to='/' search={search} hash='support'>
            {copy.support} <IconArrowUpRight aria-hidden='true' />
          </Link>
        </nav>
        <div className='nav-actions'>
          <Link className='faq-link' to='/' search={search} hash='faq'>
            {copy.faq}
          </Link>
          <Link className='mobile-download-link' to='/download' search={search}>
            {copy.downloads}
          </Link>
          <LanguageMenu locale={locale} page={page} choice={search.lang} />
          <details className='mobile-nav' ref={menu}>
            <summary aria-label={copy.menu}>
              <IconMenu2 aria-hidden='true' />
            </summary>
            <nav aria-label={copy.mobileNav}>
              <a href={`/download${searchSuffix}`} onClick={closeMenu}>
                {copy.downloads}
              </a>
              <a href={`/${searchSuffix}#scenes`} onClick={closeMenu}>
                {copy.scenes}
              </a>
              <a href={`/${searchSuffix}#support`} onClick={closeMenu}>
                {copy.support}
              </a>
              <a href={`/${searchSuffix}#faq`} onClick={closeMenu}>
                {copy.faq}
              </a>
            </nav>
          </details>
        </div>
      </div>
    </header>
  );
}

function SiteFooter({
  locale,
  search
}: {
  locale: SiteLocale;
  search: LocaleSearch;
}) {
  const copy = siteMessages[locale].common;
  return (
    <footer className='landing-footer'>
      <div className='landing-shell footer-top'>
        <div>
          <BrandLink locale={locale} search={search} small />
          <p>{copy.tagline}</p>
        </div>
        <div>
          <h2>{copy.product}</h2>
          <Link to='/download' search={search}>
            {copy.downloads}
          </Link>
          <Link to='/' search={search} hash='scenes'>
            {copy.scenes}
          </Link>
        </div>
        <div>
          <h2>{copy.support}</h2>
          <Link to='/' search={search} hash='faq'>
            {copy.faq}
          </Link>
        </div>
        <div>
          <h2>{copy.about}</h2>
          <Link to='/' search={search} hash='about'>
            {copy.aboutBrand}
          </Link>
          <Link to='/' search={search} hash='privacy'>
            {copy.privacy}
          </Link>
        </div>
      </div>
      <div className='landing-shell footer-bottom'>
        <span>© 2026 米粒AI加速器. {copy.rightsReserved}</span>
        <span className='footer-bottom-meta'>
          <a
            className='footer-beian'
            href={siteConfig.beian.href}
            target='_blank'
            rel='noreferrer'
          >
            {siteConfig.beian.text}
          </a>
          <span>{copy.termsNote}</span>
        </span>
      </div>
    </footer>
  );
}

export function PublicSite({
  children,
  locale,
  page
}: {
  children: (search: LocaleSearch) => ReactNode;
  locale: SiteLocale;
  page: PublicPath;
}) {
  const search = useSearch({
    strict: false,
    select: validateLocaleSearch,
    structuralSharing: true
  });
  return (
    <div className='landing-page' lang={locale}>
      <SiteHeader locale={locale} page={page} search={search} />
      <main>{children(search)}</main>
      <SiteFooter locale={locale} search={search} />
    </div>
  );
}
