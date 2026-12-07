// The ALTCHA widget without inline style, built by the form service: style sheet, widget, texts of one language.
const base = new URL('./', import.meta.url);
const languages = ["af","am","ar","az","be","bg","bn","bs","ca","cs","da","de","el","en","es-419","es-es","et","eu","fa","fi","fr-ca","fr-fr","ga","he","hi","hr","hu","hy","id","is","it","ja","ka","kk","ko","lb","lt","lv","me","mk","mr","mt","nb","nl","pl","pt-br","pt-pt","ro","ru","sk","sl","sq","sr","sv","sw","ta","te","th","tk","tr","uk","ur","uz","vi","yo","zh-cn","zh-hk","zh-tw"];
if (document.getElementById('altcha-css') === null) {
  const link = document.createElement('link');
  link.id = 'altcha-css';
  link.rel = 'stylesheet';
  link.href = new URL('widget.css', base).href;
  document.head.append(link);
}
await import(new URL('widget.js', base).href);
// The widget's own order: its language attribute, the page, the browser - the exact code first, else the base language.
const known = (code) => languages.find((language) => language === code)
  ?? languages.find((language) => language.split('-')[0] === code.split('-')[0]);
const widgets = [...document.querySelectorAll('altcha-widget')];
const wanted = new Set((widgets.length > 0 ? widgets : [null]).map((widget) =>
  [widget?.getAttribute('language'), document.documentElement.lang, ...(navigator.languages ?? [])]
    .filter(Boolean).map(known).find(Boolean)));
wanted.delete(undefined);
wanted.delete('en');
await Promise.all([...wanted].map((code) => import(new URL(`i18n/${code}.js`, base).href)));
