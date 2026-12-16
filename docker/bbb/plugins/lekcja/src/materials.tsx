import * as React from 'react';
import { useEffect, useState } from 'react';
import { CSS, Material, RoomData } from './types';

const PRES_EXT = /\.(pdf|pptx?|odp|docx?|odt|png|jpe?g)$/i;
const MIME: Record<string, string> = {
  pdf: 'application/pdf', ppt: 'application/vnd.ms-powerpoint',
  pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  odp: 'application/vnd.oasis.opendocument.presentation', doc: 'application/msword',
  docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  odt: 'application/vnd.oasis.opendocument.text', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg',
};

interface Props {
  room: RoomData | null;
  error: string;
  canPresent: boolean;
  onUpload: (blob: Blob, mime: string, name: string) => void;
  onReload: () => void;
  onClose: () => void;
}

export default function MaterialsPanel({ room, error, canPresent, onUpload, onReload, onClose }: Props): React.ReactElement {
  const [busy, setBusy] = useState(0);
  const [msg, setMsg] = useState('');

  useEffect(() => {
    const k = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('keydown', k);
    return () => document.removeEventListener('keydown', k);
  }, [onClose]);

  const present = async (m: Material) => {
    setBusy(m.id); setMsg('');
    try {
      const r = await fetch(m.file);
      if (!r.ok) throw new Error(String(r.status));
      const blob = await r.blob();
      const ext = (m.fileName.split('.').pop() || '').toLowerCase();
      onUpload(blob, MIME[ext] || blob.type, m.fileName);
      setMsg(`Wysłano „${m.title}”. Prezentacja pojawi się po przetworzeniu.`);
    } catch {
      setMsg('Nie udało się pobrać pliku z SZO.');
    }
    setBusy(0);
  };

  const list = room?.materials || [];
  const lesson = list.filter((m) => m.lesson);
  const rest = list.filter((m) => !m.lesson);
  const item = (m: Material) => (
    <li key={m.id}>
      <div><strong>{m.title}</strong>{m.date && <span className="tag">{m.date}</span>}</div>
      {m.desc && <p className="hint">{m.desc}</p>}
      <div className="row">
        {m.file && <a href={m.file} target="_blank" rel="noopener noreferrer">Pobierz plik{m.fileName ? ` (${m.fileName})` : ''}<span className="hint"> (nowa karta)</span></a>}
        {m.url && <a href={m.url} target="_blank" rel="noopener noreferrer">Otwórz link<span className="hint"> (nowa karta)</span></a>}
        {canPresent && m.file && PRES_EXT.test(m.fileName) && (
          <button type="button" disabled={busy !== 0} onClick={() => present(m)}>
            {busy === m.id ? 'Wysyłam…' : 'Pokaż jako prezentację'}
          </button>
        )}
      </div>
    </li>
  );

  return (
    <div className="fl" role="dialog" aria-labelledby="fl-mat-title">
      <style>{CSS}</style>
      <h2 id="fl-mat-title">Materiały lekcji</h2>
      {room?.course && <p className="hint">{room.course}{room.lesson ? ` · lekcja ${room.lesson.date}${room.lesson.from ? ' ' + room.lesson.from : ''}${room.lesson.topic ? ': ' + room.lesson.topic : ''}` : ''}</p>}
      {error && <p className="err" role="alert">{error}</p>}
      {!error && !room && <p aria-live="polite">Wczytuję…</p>}
      {room && !list.length && <p>Prowadzący nie dodał jeszcze materiałów do tej grupy.</p>}
      {lesson.length > 0 && <><h3>Dzisiejsza lekcja</h3><ul>{lesson.map(item)}</ul></>}
      {rest.length > 0 && <><h3>{lesson.length ? 'Pozostałe materiały grupy' : 'Materiały grupy'}</h3><ul>{rest.map(item)}</ul></>}
      <p className="hint" role="status" aria-live="polite">{msg}</p>
      <div className="row">
        <button type="button" onClick={onReload}>Odśwież</button>
        <button type="button" onClick={onClose}>Zamknij</button>
      </div>
    </div>
  );
}
