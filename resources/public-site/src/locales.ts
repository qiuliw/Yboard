import { en } from './messages/en';
import { zhCN } from './messages/zh-cn';
import { zhTW } from './messages/zh-tw';

export const localeLabels = {
  'zh-CN': '简体中文',
  'zh-TW': '繁體中文',
  en: 'English'
} as const;

export type SiteLocale = keyof typeof localeLabels;
export const siteLocales = Object.keys(localeLabels) as SiteLocale[];
export const defaultSiteLocale: SiteLocale = 'zh-CN';

export const siteMessages = { 'zh-CN': zhCN, 'zh-TW': zhTW, en };

export function validateLocaleSearch(search: Record<string, unknown>): { lang?: SiteLocale } {
  const { lang } = search;
  return {
    lang:
      typeof lang === 'string' && Object.hasOwn(localeLabels, lang)
        ? (lang as SiteLocale)
        : undefined
  };
}

export function browserSiteLocale(header = ''): SiteLocale {
  const preferences = header
    .split(',')
    .map((entry) => {
      const [tag, weight] = entry.trim().toLowerCase().split(';');
      const quality = weight === undefined ? 1 : Number(weight.trim().replace(/^q=/, ''));
      return { tag, quality };
    })
    .filter(({ quality }) => quality > 0 && quality <= 1);
  preferences.sort((a, b) => b.quality - a.quality);

  for (const { tag } of preferences) {
    if (/^en(?:-|$)/.test(tag)) return 'en';
    if (/^zh(?:-|$)/.test(tag)) {
      return /^zh-(?:hant|tw|hk|mo)(?:-|$)/.test(tag) ? 'zh-TW' : 'zh-CN';
    }
  }
  return defaultSiteLocale;
}
