import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

import es from './locales/es.json';
import id from './locales/id.json';
import en from './locales/en.json';
import landingEs from './locales/landing-es.json';
import landingId from './locales/landing-id.json';
import landingEn from './locales/landing-en.json';

const resources = {
    es: { translation: es, landing: landingEs },
    id: { translation: id, landing: landingId },
    en: { translation: en, landing: landingEn },
};

const documentLocale =
    typeof document !== 'undefined'
        ? (document.documentElement.lang || 'es').split('-')[0]
        : 'es';

const initialLocale = ['es', 'id', 'en'].includes(documentLocale) ? documentLocale : 'es';

i18n
    .use(initReactI18next)
    .init({
        resources,
        lng: initialLocale,
        fallbackLng: 'es',
        supportedLngs: ['es', 'id', 'en'],
        ns: ['translation', 'landing'],
        defaultNS: 'translation',
        interpolation: {
            escapeValue: false,
        },
    });

export default i18n;

export const languages = [
    { code: 'es', name: 'Español', nativeName: 'Español' },
    { code: 'id', name: 'Indonesia', nativeName: 'Indonesia' },
    { code: 'en', name: 'English', nativeName: 'English' },
];
