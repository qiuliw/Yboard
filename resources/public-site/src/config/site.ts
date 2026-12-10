export const siteConfig = {
  name: '米粒AI加速器',
  beian: {
    text: '苏ICP备2026026995号-2',
    href: 'https://beian.miit.gov.cn/'
  }
} as const;

export type SiteConfig = typeof siteConfig;
