import { createContext, useContext, useEffect, useRef, useState, type ReactNode } from 'react';

export const models = ['Bonfire', 'Bonfire S', 'Bonfire E', 'Bonfire X', 'Wildfire'] as const;
type Bike = { model: string; year: string };
const empty = { model: '', year: '' };
const bikeKey = 'btm-bike-v1';
const BikeContext = createContext({ bike: empty, choose: () => {} });
export const useBike = () => useContext(BikeContext);

export function relevance(model: string, label: string) {
  if (!model) return 0;
  if (model !== 'Bonfire' && label.includes(model)) return 2;
  if (model.startsWith('Bonfire') && /Bonfire(?! [SEX]\b)/i.test(label)) return 1;
  return 0;
}

export function BikeProvider({ children }: { children: ReactNode }) {
  const [bike, setBike] = useState(empty);
  const [persistent, setPersistent] = useState(true);
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    try {
      const saved = JSON.parse(localStorage.getItem(bikeKey) || 'null');
      if (saved && models.includes(saved.model) && typeof saved.year === 'string' && /^(?:20\d\d)?$/.test(saved.year)) setBike(saved);
    } catch { setPersistent(false); }
  }, []);
  const save = (next: Bike) => {
    setBike(next);
    try {
      if (next.model) localStorage.setItem(bikeKey, JSON.stringify(next));
      else localStorage.removeItem(bikeKey);
      setPersistent(true);
      dialog.current?.close();
    } catch { setPersistent(false); }
  };
  return <BikeContext.Provider value={{ bike, choose: () => dialog.current?.showModal() }}>
    {children}
    <dialog className="rider-dialog" ref={dialog} aria-labelledby="bike-title">
      <form key={bike.model + bike.year} className="comment-form" onSubmit={event => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        save({ model: String(data.get('model')), year: String(data.get('year')) });
      }}>
        <h2 id="bike-title">Mein Bike</h2>
        <p>Wir zeigen dir passende Themen zuerst. Die Auswahl bleibt in diesem Browser, unabhängig vom Konto. Prüfe die Passform jedes Teils separat.</p>
        <label>Modell<select name="model" defaultValue={bike.model} required><option value="">Bitte wählen</option>{models.map(model => <option key={model}>{model}</option>)}</select></label>
        <label>Baujahr (optional)<input name="year" type="number" min="2000" max={new Date().getFullYear()+1} defaultValue={bike.year} /></label>
        {!persistent && <p role="status">Browserspeicher gesperrt. Die Änderung gilt nur auf dieser Seite.</p>}
        <button className="button button-ink">Auswahl übernehmen</button>
        {bike.model && <button className="button button-ghost" type="button" onClick={() => save(empty)}>Auswahl löschen</button>}
        <button className="rider-link" type="button" onClick={() => dialog.current?.close()}>Schließen</button>
      </form>
    </dialog>
  </BikeContext.Provider>;
}

export function BikeButton() {
  const { bike, choose } = useBike();
  return <button type="button" className="bike-button" onClick={choose} aria-haspopup="dialog">
    {bike.model ? [bike.model, bike.year].filter(Boolean).join(' · ') : 'Mein Bike'} <span aria-hidden="true">{bike.model ? '✎' : '+'}</span>
  </button>;
}

// Only persist a form after the rider actually edited it. Keep different parts isolated.
export function useBrief(key: string, defaults: Record<string, string>) {
  const [draft, setDraft] = useState<Record<string, string> | null>(null);
  const [available, setAvailable] = useState(true);
  const storageKey = 'btm-brief:' + key;
  useEffect(() => {
    try {
      const value = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
      setDraft(value && Object.keys(defaults).every(k => typeof value[k] === 'string') ? value : null);
    } catch { setAvailable(false); }
  }, [storageKey]);
  const save = (next: Record<string, string> | null) => {
    setDraft(next);
    try {
      if (next) sessionStorage.setItem(storageKey, JSON.stringify(next));
      else sessionStorage.removeItem(storageKey);
      setAvailable(true);
    } catch { setAvailable(false); }
  };
  return { fields: draft ?? defaults, save, available, edited: !!draft };
}
