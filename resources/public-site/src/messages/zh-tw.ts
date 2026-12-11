import type { SiteMessages } from './zh-cn';

export const zhTW: SiteMessages = {
  common: {
    home: '首頁',
    brandHome: '米粒AI加速器 首頁',
    downloads: '下載用戶端',
    scenes: '使用情境',
    support: '客服支援',
    faq: '常見問題',
    contact: '聯絡客服',
    mainNav: '主導覽',
    mobileNav: '行動版導覽',
    menu: '導覽選單',
    language: '選擇語言',
    browserLanguage: '跟隨瀏覽器',
    product: '產品',
    about: '關於',
    aboutBrand: '關於 米粒AI加速器',
    privacy: '隱私說明',
    tagline: '簡單的網路加速服務',
    rightsReserved: '保留所有權利。',
    termsNote: '使用連線服務時，請遵守當地法律與平台服務條款'
  },
  home: {
    meta: {
      title: '米粒AI加速器 · 更順手的網路加速',
      description: '米粒AI加速器為 AI、學術搜尋和跨境工作提供清楚、穩定的網路連線。'
    },
    hero: {
      eyebrow: '米粒AI加速器 · 為日常連線準備',
      headline: '簡單的',
      accent: '網路加速服務',
      description: '用 AI、查資料，選好線路就能連。',
      download: '下載用戶端',
      scenarios: '看看能做什麼'
    },
    network: {
      label: '米粒AI加速器 多地區線路示意',
      heading: '這些地方都有我們的線路',
      illustration: '線路涵蓋示意',
      regions: { tw: '臺灣', hk: '香港', jp: '日本', us: '美國', sg: '新加坡' },
      quantity: '多',
      regionUnit: '個地區',
      routes: '基本與進階線路',
      note: '涵蓋示意 · 以實際訂閱為準'
    },
    benefits: [
      ['基本線路', '香港、日本等常用地區'],
      ['進階線路', '更多地區及線路選擇'],
      ['多台裝置', '電腦、手機可以一起用'],
      ['依裝置提供教學', '逐步完成安裝與連線']
    ],
    scenes: {
      eyebrow: '大概會用在這些時候',
      title: ['寫點東西，', '查點資料。'],
      description: 'AI 工具和學術搜尋，都是我們日常維護線路時會照顧到的用途。',
      availability:
        '平台可用性會隨線路與平台政策改變。遇到連線問題，可先查看常見問題，再聯絡客服。',
      ai: {
        label: '和 AI 一起做點事',
        title: ['寫作、寫程式，', '讓 AI 搭把手。'],
        description:
          '無論是構思文章、閱讀外文，還是排查程式碼，都可以用 ChatGPT、Claude 和 Gemini 幫忙。',
        platforms: ['構思與整理', '讀長文、寫程式', '提問、整理資訊'],
        note: '在支援的線路上，AI 服務的請求會經由對應地區連線，實際可用性以線路及平台政策為準。'
      },
      research: {
        label: '找論文與做功課',
        title: ['找到一篇論文，', '順著引用往下讀。'],
        description:
          '在 Google Scholar（Google 學術搜尋）找論文、看引用及查作者，適合課程作業、研究和日常查資料。',
        platforms: ['學術搜尋'],
        note: '付費全文需由期刊、學校或圖書館授予閱讀權限。',
        tip: '學校或圖書館有訂閱時，可以先登入機構網站，再用論文題名查找全文。'
      }
    },
    staticIp: {
      eyebrow: '說一點我們在做的服務',
      title: ['給你一個自己的', '獨享靜態 IP。'],
      description:
        '可按需加購獨享靜態 IP，開通後出口位址只歸你本人使用。目前可選美國、日本、新加坡、香港，作為流量套餐之外的獨立附加權益。',
      diagramHeading: '同一類出口，各自的靜態 IP',
      you: '你',
      yourAddress: '你的獨享靜態 IP',
      assignedToYou: '僅本人可用',
      otherUser: '另一位使用者',
      otherAddress: '另一個獨享靜態 IP',
      assignedToThem: '由對方使用',
      diagramNote: '分配示意，實際位址以開通後用戶端為準。',
      dedicatedTitle: '固定出口，減少共用干擾。',
      dedicatedText:
        '使用 AI 或 Google 學術搜尋等服務時，請求可從分配給你的靜態 IP 送出，不必與同線路其他使用者共用一個出口位址。',
      connectivityTitle: '連線體驗仍取決於實際網路。',
      connectivityText:
        '靜態 IP 只是出口身分。線路負載、電信商網路、目標服務與連線方式都會影響體驗，獨享位址不等於獨享頻寬。',
      condition:
        '獨享靜態 IP 需單獨購買並開通後才會出現在訂閱裡；未購買時繼續使用一般線路。',
      faqTitle: '獨享靜態 IP 怎麼用？',
      faqText:
        '付款開通後，重新整理用戶端訂閱即可看到本人的獨享出口。連線異常時，請核對是否選中獨享節點，並把地區、錯誤提示傳給客服。'
    },
    features: {
      eyebrow: '還有幾件你可能想知道的事',
      title: '為日常使用準備的功能',
      items: [
        ['線路的事，我們來處理', '線路與地區都有清楚的標示。遇到連線問題，可先查看常見問題。'],
        ['電腦、手機都能用', '支援 Windows、macOS、Android 和 Linux。'],
        ['多台裝置一起用', '電腦、手機及平板可同時連線，數量以目前訂閱為準。'],
        ['依裝置安裝', '下載對應系統的安裝檔。安裝或連線遇到問題時，可以聯絡客服。']
      ]
    },
    about: {
      whatTitle: '米粒AI加速器 是什麼',
      whatText:
        '米粒AI加速器是為日常使用設計的網路連線服務，幫你選擇線路，連線到 AI 工具、學術搜尋與跨境協作服務。',
      usesTitle: '可以用來做什麼',
      uses: [
        '學術與工作：瀏覽 Google Scholar、PubMed 等學術資源。',
        'AI 工具：使用 ChatGPT、Claude、Gemini 等 AI 服務。',
        '跨境協作：連線海外辦公與開發常用服務。'
      ],
      terms:
        '米粒AI加速器 提供網路連線。內容與會員權限由各平台提供。使用時請遵守當地法律及平台服務條款。',
      helpLink: '查看客服與說明',
      privacyTitle: '連線與隱私',
      privacyText:
        '連線使用加密傳輸。為維護服務、排查故障與處理安全事件，系統可能會處理必要的運作資訊。',
      privacySupport: '聯絡客服時，訊息與裝置資訊由你主動提供。',
      privacyLink: '查看客服入口'
    },
    help: {
      eyebrow: '支援中心',
      title: ['從安裝到連線，', '遇到問題可以問我們。'],
      faqAction: '查看常見問題',
      faqDescription: '查看連線及疑難排解說明。',
      downloadDescription: '選擇系統，下載安裝檔。',
      wechat: '微信客服',
      wechatScan: '用微信掃描 QR Code 加入客服。',
      wechatQr: '微信客服 QR Code',
      closeWechatQr: '關閉微信客服 QR Code',
      contactDescription: '安裝或連線遇到問題時，可以附上裝置型號和錯誤訊息。'
    }
  },
  download: {
    meta: { title: '下載用戶端 · 米粒AI加速器', description: '依裝置系統查找及下載 米粒AI加速器 安裝檔。' },
    breadcrumb: '目前位置',
    description: '選擇你的裝置，下載 米粒AI加速器。',
    platformNav: '選擇裝置系統',
    installers: '安裝檔',
    actionLabel: '下載 {platform} 用戶端',
    chooseArchitecture: '選擇 {platform} 下載架構',
    appleSilicon: 'Apple 晶片',
    loading: '載入中…',
    empty: '目前沒有可下載的安裝檔。',
    helpTitle: '安裝或連線遇到問題？',
    helpText: '聯絡我們時，可以附上裝置型號和錯誤訊息。'
  }
};
