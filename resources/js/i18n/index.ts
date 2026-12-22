import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

import es from './locales/es.json';
import id from './locales/id.json';
import en from './locales/en.json';

const resources = {
    es: { translation: es },
    id: { translation: id },
    en: { translation: en },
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
        ns: ['translation'],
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
