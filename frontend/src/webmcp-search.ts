export type WebMcpScope = 'all' | 'faq' | 'wiki' | 'repair' | 'pdf' | 'owner' | 'part';

export type WebMcpKnowledgeEntry = {
  kind: Exclude<WebMcpScope, 'all'>;
  title: string;
  text: string;
  href: string;
};

function normalizeWebMcpText(value: string): string {
  return value.toLocaleLowerCase('de').normalize('NFKC');
}

export function cleanWebMcpText(value: string): string {
  return value
    .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
    .replace(/[#*_`|]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function getWebMcpQueryTerms(query: string): string[] {
  return normalizeWebMcpText(query)
    .split(/[^\p{L}\p{N}]+/u)
    .filter((term) => term.length > 1);
}

// Correct familiar terms only. Preserve model numbers and numeric error codes.
const dictionary = ['akkuversand', 'versenden', 'verschicken', 'einschicken', 'batterie', 'ladegerät',
  'bremsbeläge', 'display', 'bonfire', 'wildfire', 'controller', 'fehlercode', 'werkstatt', 'handbuch', 'insolvenz'];
function oneEdit(a: string, b: string) {
  if (Math.abs(a.length - b.length) > 1) return false;
  if (a.length > b.length) return oneEdit(b, a);
  let i = 0;
  while (i < a.length && a[i] === b[i]) i++;
  if (a.length !== b.length) return a.slice(i) === b.slice(i + 1);
  return a.slice(i + 1) === b.slice(i + 1)
    || (a[i] === b[i + 1] && a[i + 1] === b[i] && a.slice(i + 2) === b.slice(i + 2));
}

const aliases: Record<string, string> = {
  akkuversand: 'akku versand', batterieversand: 'akku versand', batterie: 'akku', akkus: 'akku',
  versenden: 'versand', verschicken: 'versand', schicken: 'versand', einschicken: 'versand',
  rückversand: 'versand', werkstätten: 'werkstatt', bremsbelaege: 'bremsbeläge', ladegeraet: 'ladegerät',
};

export function searchTerms(value: string) {
  return getWebMcpQueryTerms(value.slice(0, 120)).flatMap(word => {
    const term = word.length >= 5 && !/\d/.test(word) && !dictionary.includes(word)
      ? dictionary.find(candidate => oneEdit(word, candidate)) ?? word : word;
    return Object.prototype.hasOwnProperty.call(aliases, term) ? aliases[term].split(' ') : [term];
  });
}

export function rankKnowledge<T extends WebMcpKnowledgeEntry>(entries: T[], query: string, scope: WebMcpScope): T[] {
  const raw = normalizeWebMcpText(query.trim().slice(0, 120));
  if (!raw) return [];
  const terms = searchTerms(raw);
  const shipping = terms.includes('versand') && terms.some(t => t.includes('akku'));
  return entries.flatMap(entry => {
    if (scope !== 'all' && entry.kind !== scope) return [];
    const title = normalizeWebMcpText(entry.title);
    const text = title + ' ' + normalizeWebMcpText(entry.text);
    const exact = text.includes(raw);
    const direct = shipping && entry.href.endsWith('#akkuversand');
    if (!direct && !exact && (!terms.length || !terms.every(term => text.includes(term) || (term === 'akku' && text.includes('batterie'))))) return [];
    const score = (direct ? 100 : 0) + (title.includes(raw) ? 20 : 0) + (exact ? 10 : 0)
      + terms.filter(t => title.includes(t)).length * 3;
    return [{ entry, score }];
  }).sort((a,b) => b.score - a.score || a.entry.title.localeCompare(b.entry.title, 'de')).map(item => item.entry);
}

export function webMcpExcerpt(text: string, query: string): string {
  const cleaned = cleanWebMcpText(text);
  const lowerText = normalizeWebMcpText(cleaned);
  const normalizedQuery = normalizeWebMcpText(query);
  const queryTerms = getWebMcpQueryTerms(query);
  const matchedTerm = queryTerms.find((term) => lowerText.includes(term));
  const matchIndex = lowerText.indexOf(normalizedQuery) >= 0
    ? lowerText.indexOf(normalizedQuery)
    : matchedTerm ? lowerText.indexOf(matchedTerm) : -1;
  const matchLength = matchIndex >= 0 && lowerText.slice(matchIndex, matchIndex + normalizedQuery.length) === normalizedQuery
    ? query.length
    : matchedTerm?.length ?? query.length;

  if (matchIndex < 0) return `${cleaned.slice(0, 180)}${cleaned.length > 180 ? ' …' : ''}`;

  const start = Math.max(0, matchIndex - 55);
  const end = Math.min(cleaned.length, matchIndex + matchLength + 125);
  return `${start > 0 ? '…' : ''}${cleaned.slice(start, end)}${end < cleaned.length ? ' …' : ''}`;
}

export function searchBtmKnowledge(
  entries: WebMcpKnowledgeEntry[],
  siteOrigin: string,
  queryValue: unknown,
  scopeValue: unknown,
): string {
  const query = typeof queryValue === 'string' ? queryValue.trim().slice(0, 120) : '';
  const requestedScope = typeof scopeValue === 'string' ? scopeValue : 'all';
  const scope: WebMcpScope = ['all', 'faq', 'wiki', 'repair', 'pdf', 'owner', 'part'].includes(requestedScope)
    ? requestedScope as WebMcpScope
    : 'all';

  if (!query) {
    return JSON.stringify({ ok: false, message: 'Bitte gib einen Suchbegriff für FAQ, Wiki, PDFs oder Reparaturhilfe an.' });
  }

  const matches = rankKnowledge(entries, query, scope);
  const results = matches.slice(0, 4).map((entry) => ({
    type: entry.kind,
    title: entry.title,
    excerpt: webMcpExcerpt(entry.text, query),
    url: new URL(entry.href, siteOrigin).href,
  }));

  return JSON.stringify({
    ok: true,
    query,
    scope,
    resultCount: matches.length,
    truncated: matches.length > results.length,
    results,
  });
}
