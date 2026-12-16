import * as React from 'react';
import { useEffect, useState } from 'react';
import { Block, Leader, Person } from './types';

const BLUE = '#1E6DFF';
const css = `
.fh{font:14px/1.4 system-ui,sans-serif;color:#1a1a1a;padding:16px;width:460px;max-height:70vh;overflow:auto}
.fh h2{font-size:16px;margin:0 0 12px}
.fh label{display:block;font-weight:600;margin:8px 0 4px}
.fh select,.fh input{font:inherit;padding:4px 6px;border:1px solid #6b6b6b;border-radius:4px;background:#fff;color:#1a1a1a}
.fh table{border-collapse:collapse;width:100%;margin-top:4px}
.fh th,.fh td{border-bottom:1px solid #d0d0d0;padding:4px;text-align:left}
.fh td input{width:70px}
.fh .row{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.fh button{font:inherit;padding:6px 12px;border-radius:4px;border:1px solid ${BLUE};background:#fff;color:#0b4fc8;cursor:pointer}
.fh button.primary{background:${BLUE};color:#fff;font-weight:700}
.fh button:disabled{opacity:.5;cursor:not-allowed}
.fh :focus-visible{outline:3px solid #0b4fc8;outline-offset:2px}
.fh .hint{color:#4a4a4a;font-size:13px;margin:6px 0 0}
.fh .err{color:#b00020;font-weight:600}
`;

interface Props {
  mods: Person[];
  aId: string;
  bId: string;
  blocks: Block[];
  defMinutes: number;
  onClose: () => void;
  onSave: (a: string, b: string, blocks: Block[]) => void;
  onStart: (a: string, b: string, blocks: Block[]) => void;
}

export default function Panel({ mods, aId, bId, blocks, defMinutes, onClose, onSave, onStart }: Props): React.ReactElement {
  const [a, setA] = useState(aId);
  const [b, setB] = useState(bId);
  const [rows, setRows] = useState<Block[]>(blocks);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  const bad = !a || !b || a === b;
  const clean = rows.map((r) => ({
    leader: r.leader,
    slide: r.slide && r.slide > 0 ? Math.floor(r.slide) : null,
    minutes: r.minutes > 0 ? r.minutes : defMinutes,
  }));
  const upd = (i: number, patch: Partial<Block>) => { setSaved(false); setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r))); };

  const sel = (id: string, val: string, set: (v: string) => void, label: string) => (
    <>
      <label htmlFor={id}>{label}</label>
      <select id={id} value={val} onChange={(e) => { setSaved(false); set(e.target.value); }}>
        <option value="">— wybierz moderatora —</option>
        {mods.map((m) => <option key={m.userId} value={m.userId}>{m.name}</option>)}
      </select>
    </>
  );

  return (
    <div className="fh" role="dialog" aria-labelledby="fh-title">
      <style>{css}</style>
      <h2 id="fh-title">Prowadzący i plan bloków</h2>
      {sel('fh-a', a, setA, 'Prowadzący A')}
      {sel('fh-b', b, setB, 'Prowadzący B')}
      {bad && <p className="err" role="alert">Wybierz dwie różne osoby z rolą moderatora.</p>}

      <label id="fh-plan">Plan bloków</label>
      {rows.length ? (
        <table aria-labelledby="fh-plan">
          <thead><tr><th scope="col">Blok</th><th scope="col">Prowadzi</th><th scope="col">Slajd startowy</th><th scope="col">Minuty</th><th scope="col"><span className="hint">Akcje</span></th></tr></thead>
          <tbody>
            {rows.map((r, i) => (
              <tr key={i}>
                <th scope="row">{i + 1}</th>
                <td>
                  <select aria-label={`Blok ${i + 1}: prowadzi`} value={r.leader} onChange={(e) => upd(i, { leader: e.target.value as Leader })}>
                    <option value="A">A</option>
                    <option value="B">B</option>
                  </select>
                </td>
                <td>
                  <input type="number" min={1} aria-label={`Blok ${i + 1}: slajd startowy (puste = bez zmiany)`} value={r.slide ?? ''}
                    onChange={(e) => upd(i, { slide: e.target.value ? Number(e.target.value) : null })} />
                </td>
                <td>
                  <input type="number" min={1} aria-label={`Blok ${i + 1}: minuty`} value={r.minutes}
                    onChange={(e) => upd(i, { minutes: Number(e.target.value) })} />
                </td>
                <td><button type="button" aria-label={`Usuń blok ${i + 1}`} onClick={() => { setSaved(false); setRows(rows.filter((_, j) => j !== i)); }}>Usuń</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <p className="hint">Bez planu przycisk „Przełącz prowadzącego” zamienia A ↔ B, a licznik odmierza {defMinutes} min.</p>
      )}
      <div className="row">
        <button type="button" onClick={() => {
          setSaved(false);
          const last = rows[rows.length - 1];
          setRows([...rows, { leader: last?.leader === 'A' ? 'B' : 'A', slide: null, minutes: defMinutes }]);
        }}>Dodaj blok</button>
      </div>
      <p className="hint">Slajd startowy ustawia się, gdy prowadzący bloku przejmie prezentację. Puste pole = slajd bez zmiany.</p>

      <div className="row">
        <button type="button" className="primary" disabled={bad} onClick={() => { onSave(a, b, clean); setSaved(true); }}>Zapisz</button>
        <button type="button" disabled={bad} onClick={() => onStart(a, b, clean)}>Zapisz i zacznij od bloku 1</button>
        <button type="button" onClick={onClose}>Zamknij</button>
      </div>
      <p className="hint" role="status" aria-live="polite">{saved ? 'Zapisano. Widzą to wszyscy moderatorzy.' : ''}</p>
    </div>
  );
}
