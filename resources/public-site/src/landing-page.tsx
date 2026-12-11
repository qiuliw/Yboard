import { useRef } from 'react';
import { Link } from '@tanstack/react-router';
import {
  IconArrowUpRight,
  IconBook2,
  IconChevronRight,
  IconCloud,
  IconCode,
  IconDeviceMobile,
  IconDownload,
  IconGlobe,
  IconLock,
  IconMessageCircle,
  IconRoute,
  IconSparkles,
  IconX
} from '@tabler/icons-react';
import { Card, CardContent } from '@/components/ui/card';
import { BrandMark, PublicSite } from './public-site';
import { siteMessages, type SiteLocale } from './locales';
import type { SiteMessages } from './messages/zh-cn';
import wechatSupportUrl from './assets/wechat-support.jpg';

const scenes = [
  {
    id: 'ai',
    icon: IconSparkles,
    platforms: [
      { name: 'ChatGPT', tone: 'platform-black', mark: 'C' },
      { name: 'Claude', tone: 'platform-orange', mark: '✳' },
      { name: 'Gemini', tone: 'platform-rainbow', mark: '✦' }
    ]
  },
  {
    id: 'research',
    icon: IconCode,
    platforms: [{ name: 'Google Scholar', tone: 'platform-scholar', mark: '◆' }]
  }
] as const;

const benefitIcons = [IconGlobe, IconRoute, IconDeviceMobile, IconBook2];
const featureIcons = [IconRoute, IconDeviceMobile, IconCloud, IconBook2];

type Scene = (typeof scenes)[number];

function PlatformList({
  platforms,
  details
}: {
  platforms: Scene['platforms'];
  details: string[];
}) {
  return (
    <ul className='platform-list'>
      {platforms.map((platform, index) => (
        <li key={platform.name}>
          <span className='platform-name'>
            <span className={`platform-icon ${platform.tone}`}>{platform.mark}</span>
            <strong>{platform.name}</strong>
          </span>
          <span className='platform-detail'>{details[index]}</span>
        </li>
      ))}
    </ul>
  );
}

function NetworkArt({ locale }: { locale: SiteLocale }) {
  const copy = siteMessages[locale].home.network;
  const regions = [
    { id: 'tw', english: 'Taiwan', flag: '', className: 'pin-tw' },
    { id: 'hk', english: 'Hong Kong', flag: '🇭🇰', className: 'pin-hk' },
    { id: 'jp', english: 'Japan', flag: '🇯🇵', className: 'pin-jp' },
    { id: 'us', english: 'United States', flag: '🇺🇸', className: 'pin-us' },
    { id: 'sg', english: 'Singapore', flag: '🇸🇬', className: 'pin-sg' }
  ] as const;
  return (
    <div className='network-art' aria-label={copy.label}>
      <div className='network-topline'>
        <span>{copy.heading}</span>
        <span>{copy.illustration}</span>
      </div>
      <div className='network-globe' aria-hidden='true'>
        <i />
        <i />
        <i />
        <i />
      </div>
      <div className='network-hub'>
        <BrandMark />
      </div>
      {regions.map((region) => (
        <div className={`region-pin ${region.className}`} key={region.id}>
          {region.flag ? (
            <span className='region-flag' aria-hidden='true'>
              {region.flag}
            </span>
          ) : null}
          <span>
            <strong>{copy.regions[region.id]}</strong>
            {locale !== 'en' && <small lang='en'>{region.english}</small>}
          </span>
        </div>
      ))}
      <div className='network-caption'>
        <span>
          <strong>{copy.quantity}</strong>
          {copy.regionUnit}
          <small>{copy.routes}</small>
        </span>
        <small>{copy.note}</small>
      </div>
    </div>
  );
}

function EverydayCard({
  scene,
  copy
}: {
  scene: Scene;
  copy: SiteMessages['home']['scenes'][Scene['id']];
}) {
  const SceneIcon = scene.icon;
  return (
    <article className='everyday-card'>
      <div className='chapter-label'>
        <SceneIcon aria-hidden='true' />
        {copy.label}
      </div>
      <h3>
        {copy.title[0]}
        <br />
        {copy.title[1]}
      </h3>
      <p className='everyday-description'>{copy.description}</p>
      <PlatformList platforms={scene.platforms} details={copy.platforms} />
      <p className='everyday-note'>{copy.note}</p>
      {'tip' in copy && <p className='everyday-tip'>{copy.tip}</p>}
    </article>
  );
}

export default function LandingPage({ locale }: { locale: SiteLocale }) {
  const { common, home } = siteMessages[locale];
  const { hero, scenes: sceneCopy, staticIp, features, about, help } = home;
  const supportDialog = useRef<HTMLDialogElement>(null);

  return (
    <PublicSite locale={locale} page='/'>
      {(search) => (
        <>
          <section className='hero'>
            <div className='landing-shell hero-grid'>
              <div className='hero-copy'>
                <p className='eyebrow'>
                  <span />
                  {hero.eyebrow}
                </p>
                <h1>
                  {hero.headline}
                  <br />
                  <em>{hero.accent}</em>
                </h1>
                <p className='hero-description'>{hero.description}</p>
                <div className='hero-actions'>
                  <Link className='button button-primary' to='/download' search={search}>
                    {hero.download} <IconArrowUpRight aria-hidden='true' />
                  </Link>
                  <a className='button button-quiet' href='#scenes'>
                    {hero.scenarios}
                  </a>
                </div>
              </div>
              <NetworkArt locale={locale} />
            </div>
          </section>

          <div className='landing-shell trust-strip'>
            {home.benefits.map(([title, description], index) => {
              const BenefitIcon = benefitIcons[index];
              return (
                <div key={title}>
                  <BenefitIcon aria-hidden='true' />
                  <span>
                    <strong>{title}</strong>
                    <small>{description}</small>
                  </span>
                </div>
              );
            })}
          </div>

          <section className='landing-shell scenes-section' id='scenes'>
            <p className='eyebrow eyebrow-muted'>{sceneCopy.eyebrow}</p>
            <h2>
              {sceneCopy.title[0]}
              <br />
              {sceneCopy.title[1]}
            </h2>
            <p className='section-lede'>{sceneCopy.description}</p>
            <div className='everyday-grid'>
              {scenes.map((scene) => (
                <EverydayCard key={scene.id} scene={scene} copy={sceneCopy[scene.id]} />
              ))}
            </div>
            <p className='availability-note'>{sceneCopy.availability}</p>
          </section>

          <section className='technology-section' id='static-ip'>
            <div className='landing-shell technology-intro'>
              <div>
                <p className='eyebrow'>{staticIp.eyebrow}</p>
                <h2>
                  {staticIp.title[0]}
                  <br />
                  {staticIp.title[1]}
                </h2>
              </div>
              <p>{staticIp.description}</p>
            </div>
            <div className='landing-shell technology-body'>
              <figure className='ipv6-diagram'>
                <figcaption>{staticIp.diagramHeading}</figcaption>
                <div>
                  <span>{staticIp.you}</span>
                  <b aria-hidden='true'>→</b>
                  <strong>
                    {staticIp.yourAddress}
                    <small>{staticIp.assignedToYou}</small>
                  </strong>
                </div>
                <div>
                  <span>{staticIp.otherUser}</span>
                  <b aria-hidden='true'>→</b>
                  <strong>
                    {staticIp.otherAddress}
                    <small>{staticIp.assignedToThem}</small>
                  </strong>
                </div>
                <p>{staticIp.diagramNote}</p>
              </figure>
              <div className='technology-copy'>
                <h3>{staticIp.dedicatedTitle}</h3>
                <p>{staticIp.dedicatedText}</p>
                <h3>{staticIp.connectivityTitle}</h3>
                <p>{staticIp.connectivityText}</p>
                <p className='condition-note'>{staticIp.condition}</p>
              </div>
            </div>
            <details className='landing-shell technology-faq' id='faq'>
              <summary>
                {staticIp.faqTitle} <IconChevronRight aria-hidden='true' />
              </summary>
              <p>{staticIp.faqText}</p>
            </details>
          </section>

          <section className='features-section'>
            <div className='landing-shell'>
              <p className='eyebrow eyebrow-muted'>{features.eyebrow}</p>
              <h2>{features.title}</h2>
              <div className='features-grid'>
                {features.items.map(([title, description], index) => {
                  const FeatureIcon = featureIcons[index];
                  return (
                    <div key={title}>
                      <span className='feature-icon'>
                        <FeatureIcon aria-hidden='true' />
                      </span>
                      <h3>{title}</h3>
                      <p>{description}</p>
                    </div>
                  );
                })}
              </div>
            </div>
          </section>

          <section className='landing-shell about-section' id='about'>
            <div className='about-copy'>
              <h2>👋 {common.aboutBrand}</h2>
              <h3>{about.whatTitle}</h3>
              <p>{about.whatText}</p>
              <h3>{about.usesTitle}</h3>
              <ul>
                {about.uses.map((use) => (
                  <li key={use}>{use}</li>
                ))}
              </ul>
              <p>{about.terms}</p>
              <a className='text-link' href='#support'>
                {about.helpLink} <IconArrowUpRight aria-hidden='true' />
              </a>
            </div>
            <Card className='privacy-card' id='privacy'>
              <CardContent>
                <span className='feature-icon'>
                  <IconLock aria-hidden='true' />
                </span>
                <h3>{about.privacyTitle}</h3>
                <p>{about.privacyText}</p>
                <p className='muted'>{about.privacySupport}</p>
                <a className='text-link' href='#support'>
                  {about.privacyLink} <IconArrowUpRight aria-hidden='true' />
                </a>
              </CardContent>
            </Card>
          </section>

          <section className='support-section' id='support'>
            <div className='landing-shell'>
              <div className='support-heading'>
                <div>
                  <p className='eyebrow'>{help.eyebrow}</p>
                  <h2>
                    {help.title[0]}
                    <br className='support-heading-break' />
                    {help.title[1]}
                  </h2>
                </div>
                <a className='button button-primary' href='#faq'>
                  {help.faqAction} <IconArrowUpRight aria-hidden='true' />
                </a>
              </div>
              <div className='support-grid'>
                <a href='#faq'>
                  <IconBook2 />
                  <span>
                    <strong>{common.faq}</strong>
                    <small>{help.faqDescription}</small>
                  </span>
                  <IconChevronRight />
                </a>
                <Link to='/download' search={search} id='download'>
                  <IconDownload />
                  <span>
                    <strong>{common.downloads}</strong>
                    <small>{help.downloadDescription}</small>
                  </span>
                  <IconChevronRight />
                </Link>
                <button type='button' aria-haspopup='dialog' onClick={() => supportDialog.current?.showModal()}>
                  <IconMessageCircle aria-hidden='true' />
                  <span>
                    <strong>{help.wechat}</strong>
                    <small>{help.wechatScan}</small>
                  </span>
                  <IconChevronRight aria-hidden='true' />
                </button>
              </div>
              <dialog ref={supportDialog} className='support-qr-dialog' aria-labelledby='support-qr-title'>
                <form method='dialog'>
                  <h3 id='support-qr-title'>{help.wechat}</h3>
                  <button type='submit' aria-label={help.closeWechatQr}>
                    <IconX aria-hidden='true' />
                  </button>
                </form>
                <img src={wechatSupportUrl} alt={help.wechatQr} width={1074} height={1455} loading='lazy' />
              </dialog>
            </div>
          </section>
        </>
      )}
    </PublicSite>
  );
}
