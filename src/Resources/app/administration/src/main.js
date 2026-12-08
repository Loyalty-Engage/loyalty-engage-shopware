import enGBSnippets from './snippet/en-GB.json';
import deDeSnippets from './snippet/de-DE.json';
import nlNLSnippets from './snippet/nl-NL.json';
import './module/loyalty-shop-cms';
import './module/personalizations';
import './module/channel-inheritance';

const { Locale } = Shopware;

Locale.extend('en-GB', enGBSnippets);
Locale.extend('de-DE', deDeSnippets);
Locale.extend('nl-NL', nlNLSnippets);
