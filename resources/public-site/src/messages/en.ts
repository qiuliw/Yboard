import type { SiteMessages } from './zh-cn';

export const en: SiteMessages = {
  common: {
    home: 'Home',
    brandHome: 'Mili AI home',
    downloads: 'Downloads',
    scenes: 'Use cases',
    support: 'Support',
    faq: 'FAQ',
    contact: 'Contact support',
    mainNav: 'Main navigation',
    mobileNav: 'Mobile navigation',
    menu: 'Navigation menu',
    language: 'Choose language',
    browserLanguage: 'Use browser language',
    product: 'Product',
    about: 'About',
    aboutBrand: 'About Mili AI',
    privacy: 'Privacy',
    tagline: 'A simpler way to connect',
    rightsReserved: 'All rights reserved.',
    termsNote: 'Follow local laws and the terms of the services you use.'
  },
  home: {
    meta: {
      title: 'Mili AI · A simpler way to connect',
      description:
        'Find the right connection for AI tools, academic research, and working across borders.'
    },
    hero: {
      eyebrow: 'Mili AI · Built for everyday connections',
      headline: 'A simpler way',
      accent: 'to connect',
      description: 'Pick a route for AI tools or research.',
      download: 'Download the app',
      scenarios: 'Explore use cases'
    },
    network: {
      label: 'Illustration of Mili AI routes across regions',
      heading: 'Where you can connect',
      illustration: 'Illustrative coverage',
      regions: { tw: 'Taiwan', hk: 'Hong Kong', jp: 'Japan', us: 'United States', sg: 'Singapore' },
      quantity: 'Multiple',
      regionUnit: 'regions',
      routes: 'Basic and advanced routes',
      note: 'Coverage depends on your subscription.'
    },
    benefits: [
      ['Basic routes', 'Popular regions such as Hong Kong and Japan'],
      ['Advanced routes', 'More regions and routes to choose from'],
      ['Multiple devices', 'Connect on your computer and phone'],
      ['Device guides', 'Step-by-step setup and connection help']
    ],
    scenes: {
      eyebrow: 'Everyday use cases',
      title: ['Write something.', 'Find a paper.'],
      description: 'We maintain routes for AI tools and academic search.',
      availability:
        'Availability depends on the route and platform policies. If you have trouble connecting, check the FAQ or contact support.',
      ai: {
        label: 'AI tools',
        title: ['Get a hand with', 'writing and coding.'],
        description:
          'Use ChatGPT, Claude, or Gemini to brainstorm, make sense of a long article, or work through a tricky piece of code.',
        platforms: ['Brainstorm and outline', 'Read and code', 'Ask and organize'],
        note: 'On supported routes, requests to AI services connect through the selected region. Availability depends on the route and platform policies.'
      },
      research: {
        label: 'Research and study',
        title: ['Find a paper.', 'Follow its citations.'],
        description:
          'Use Google Scholar to find papers, read citations, and look up authors for coursework, research, or everyday reading.',
        platforms: ['Academic search'],
        note: 'Paywalled articles still require access through the journal, your school, or your library.',
        tip: 'If your institution has a subscription, sign in through its library and search for the paper by title.'
      }
    },
    staticIp: {
      eyebrow: 'An add-on we offer',
      title: ['A dedicated static IP', 'of your own.'],
      description:
        'Add a dedicated static IP when you need a private exit address. Available for the United States, Japan, Singapore, and Hong Kong, sold separately from your traffic plan.',
      diagramHeading: 'Same kind of exit, separate static IPs',
      you: 'You',
      yourAddress: 'Your dedicated static IP',
      assignedToYou: 'Only for you',
      otherUser: 'Another user',
      otherAddress: 'A separate static IP',
      assignedToThem: 'Assigned to them',
      diagramNote: 'Illustrative only. See the app for the address assigned after purchase.',
      dedicatedTitle: 'A fixed exit, not shared with others',
      dedicatedText:
        'When you use AI tools or Google Scholar, requests can leave through the static IP assigned to you instead of a shared exit.',
      connectivityTitle: 'Connection quality still depends on the network',
      connectivityText:
        'A static IP is only the exit identity. Route load, your provider, destination, and connection method still affect performance. Dedicated does not mean reserved bandwidth.',
      condition:
        'A dedicated static IP appears in your subscription only after you buy and activate it. Without it, you keep using regular routes.',
      faqTitle: 'How do I use a dedicated static IP?',
      faqText:
        'After purchase, refresh the app subscription to see your dedicated exit. If the connection fails, confirm that node is selected, then send support the region and error message.'
    },
    features: {
      eyebrow: 'Everyday features',
      title: 'What comes with Mili AI',
      items: [
        [
          'Clear route names',
          'Routes are labeled by region. Check the FAQ if you run into a connection problem.'
        ],
        ['Desktop and mobile apps', 'Supports Windows, macOS, Android, and Linux.'],
        [
          'Connect multiple devices',
          'Use your computer, phone, or tablet together within the limits of your subscription.'
        ],
        [
          'Install for your device',
          'Download the installer for your system. Contact support if you run into problems setting up or connecting.'
        ]
      ]
    },
    about: {
      whatTitle: 'What is Mili AI?',
      whatText:
        'Mili AI is an everyday network connection service that helps you choose routes for AI tools, research, and working across borders.',
      usesTitle: 'What can I use it for?',
      uses: [
        'Study and work: Access resources such as Google Scholar and PubMed.',
        'AI tools: Use services such as ChatGPT, Claude, and Gemini.',
        'Cross-border work: Reach overseas office and development services.'
      ],
      terms:
        'Mili AI provides the connection. Content and subscriptions are provided by each platform. Please follow local laws and the terms of the services you use.',
      helpLink: 'Get help and support',
      privacyTitle: 'Connection privacy',
      privacyText:
        'Connections are encrypted in transit. We may process operational information needed to maintain the service, troubleshoot problems, and respond to security incidents.',
      privacySupport:
        'You choose which messages and device details to share when contacting support.',
      privacyLink: 'Find customer support'
    },
    help: {
      eyebrow: 'Help center',
      title: ['From setup to connection.', 'We can help.'],
      faqAction: 'Read the FAQ',
      faqDescription: 'Connection and troubleshooting help.',
      downloadDescription: 'Choose your system and download the installer.',
      wechat: 'WeChat support',
      wechatScan: 'Scan with WeChat to add support.',
      wechatQr: 'WeChat support QR code',
      closeWechatQr: 'Close the WeChat support QR code',
      contactDescription: 'Include your device model and any error message when asking for help.'
    }
  },
  download: {
    meta: {
      title: 'Downloads · Mili AI',
      description: 'Find and download the Mili AI installer for your device.'
    },
    breadcrumb: 'Breadcrumb',
    description: 'Choose your device to download Mili AI.',
    platformNav: 'Choose an operating system',
    installers: 'Installers',
    actionLabel: 'Download Mili AI for {platform}',
    chooseArchitecture: 'Choose a {platform} download architecture',
    appleSilicon: 'Apple Silicon',
    loading: 'Loading…',
    empty: 'No downloads are available right now.',
    helpTitle: 'Having trouble installing or connecting?',
    helpText: 'Include your device model and any error message when you contact us.'
  }
};
