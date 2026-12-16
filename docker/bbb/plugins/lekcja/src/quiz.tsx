import * as React from 'react';
import { useEffect, useState } from 'react';
import { Asked, CSS, PollRow, Question, StaffData } from './types';

interface Props {
  staff: StaffData | null;
  error: string;
  isPresenter: boolean;
  current: PollRow | null;
  asked: Asked[];
  saveMsg: string;
  saving: boolean;
  onAsk: (testId: number, q: Question) => void;
  onPublish: (pollId: string) => void;
  onSave: (testId: number) => void;
  onReload: () => void;
  onClose: () => void;
}

export default function QuizPanel(p: Props): React.ReactElement {
  const tests = p.staff?.tests || [];
  const [testId, setTestId] = useState<number>(0);
  const test = tests.find((t) => t.id === testId) || tests[0];

  useEffect(() => {
    const k = (e: KeyboardEvent) => { if (e.key === 'Escape') p.onClose(); };
    document.addEventListener('keydown', k);
    return () => document.removeEventListener('keydown', k);
  }, [p.onClose]);

  const running = !!p.current && !p.current.ended && !p.current.published;
  const askedIds = new Set(p.asked.filter((a) => a.testId === test?.id).map((a) => a.question.id));

  return (
    <div className="fl" role="dialog" aria-labelledby="fl-quiz-title">
      <style>{CSS}</style>
      <h2 id="fl-quiz-title">Szybki test</h2>
      {p.error && <p className="err" role="alert">{p.error}</p>}
      {!p.error && !p.staff && <p aria-live="polite">Wczytuję testy z SZO…</p>}
      {p.staff && !tests.length && <p>Ta grupa nie ma w SZO testów z pytaniami jednokrotnego lub wielokrotnego wyboru.</p>}
      {!p.isPresenter && tests.length > 0 && <p className="hint">Pytania może zadawać tylko prezenter. Przejmij prezentację, żeby zacząć.</p>}

      {tests.length > 0 && test && (
        <>
          <label htmlFor="fl-test">Test</label>
          <select id="fl-test" value={test.id} onChange={(e) => setTestId(Number(e.target.value))}>
            {tests.map((t) => <option key={t.id} value={t.id}>{t.title} ({t.questions.length} pyt.)</option>)}
          </select>

          {p.current && (
            <div aria-live="polite">
              <h3>Bieżące pytanie</h3>
              <p>{p.current.questionText}</p>
              <p className="hint">Odpowiedzi: {p.current.numResponders}{p.current.published ? ' · wyniki pokazane' : ''}</p>
              {running && <div className="row"><button type="button" className="primary" onClick={() => p.onPublish(p.current!.pollId)}>Zakończ i pokaż wyniki</button></div>}
            </div>
          )}

          <h3>Pytania</h3>
          <ul>
            {test.questions.map((q, i) => (
              <li key={q.id}>
                <div><strong>{i + 1}.</strong> {q.prompt}{q.type === 'multi' && <span className="tag">wielokrotny wybór</span>}{askedIds.has(q.id) && <span className="tag">zadane</span>}</div>
                <div className="row">
                  <button type="button" disabled={!p.isPresenter || running} onClick={() => p.onAsk(test.id, q)}
                    aria-label={`Zadaj pytanie ${i + 1}`}>{askedIds.has(q.id) ? 'Zadaj ponownie' : 'Zadaj'}</button>
                </div>
              </li>
            ))}
          </ul>

          <div className="row">
            <button type="button" className="primary" disabled={!askedIds.size || p.saving || running} onClick={() => p.onSave(test.id)}>
              {p.saving ? 'Zapisuję…' : `Zapisz wyniki w SZO (${askedIds.size} pyt.)`}
            </button>
          </div>
          <p className="hint">Zapis tworzy w SZO podejście do testu tylko z zadanych pytań. Liczą się osoby, które weszły na zajęcia z panelu kursanta.</p>
        </>
      )}
      <p role="status" aria-live="polite" className={p.saveMsg.startsWith('Zapisano') ? 'ok' : 'hint'}>{p.saveMsg}</p>
      <div className="row">
        <button type="button" onClick={p.onReload}>Odśwież</button>
        <button type="button" onClick={p.onClose}>Zamknij</button>
      </div>
    </div>
  );
}
