import * as React from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import * as ReactDOM from 'react-dom/client';
import {
  BbbPluginSdk,
  PluginApi,
  NavBarButton,
  NavBarItemPosition,
  FloatingWindow,
} from 'bigbluebutton-html-plugin-sdk';
import { Asked, PollRow, PollUserRow, Question, RoomData, StaffData } from './types';
import MaterialsPanel from './materials';
import QuizPanel from './quiz';

const CREATE_POLL = `mutation FeerPollCreate($pollId: String!, $pollType: String!, $secretPoll: Boolean!, $question: String!,
  $multipleResponse: Boolean!, $quiz: Boolean!, $answers: [String]!, $correctAnswer: String) {
  pollCreate(pollId: $pollId, pollType: $pollType, secretPoll: $secretPoll, question: $question,
    multipleResponse: $multipleResponse, quiz: $quiz, answers: $answers, correctAnswer: $correctAnswer)
}`;
const PUBLISH_POLL = `mutation FeerPollPublish($pollId: String!, $showAnswer: Boolean) {
  pollPublishResult(pollId: $pollId, showAnswer: $showAnswer)
}`;
const POLLS = `subscription FeerPolls {
  poll(order_by: {createdAt: desc}, limit: 30) { pollId questionText numResponders published ended }
}`;
const POLL_USERS = `subscription FeerPollUsers {
  poll_user { pollId optionIds responded user { extId name } }
}`;

const USER_META = `subscription FeerUserMeta {
  user_metadata { parameter value }
}`;

const ASKED_KEY = 'feer-lekcja-asked';
const label = (s: string) => (s.length > 80 ? s.slice(0, 79) + '…' : s);

async function getJson<T>(url: string): Promise<T> {
  const r = await fetch(url, { credentials: 'omit' });
  if (!r.ok) throw new Error(String(r.status));
  return r.json();
}

export default function LekcjaPlugin({ pluginUuid }: { pluginUuid: string }): React.ReactElement {
  BbbPluginSdk.initialize(pluginUuid);
  const api: PluginApi = BbbPluginSdk.getPluginApi(pluginUuid);

  const me = api.useCurrentUser()?.data;
  const isMod = me?.role === 'MODERATOR';
  const isPresenter = !!me?.presenter;
  const polls: PollRow[] = (api.useCustomSubscription<{ poll: PollRow[] }>(POLLS)?.data as any)?.poll || [];
  const pollUsers: PollUserRow[] = (api.useCustomSubscription<{ poll_user: PollUserRow[] }>(POLL_USERS)?.data as any)?.poll_user || [];
  const meta = (api.useCustomSubscription<{ user_metadata: { parameter: string; value: string }[] }>(USER_META)?.data as any)?.user_metadata as { parameter: string; value: string }[] | undefined;
  const roomUrl = meta?.find((m) => m.parameter === 'feer_room')?.value || '';
  const staffUrl = meta?.find((m) => m.parameter === 'feer_staff')?.value || '';
  const [createPoll] = api.useCustomMutation<any>(CREATE_POLL);
  const [publishPoll] = api.useCustomMutation<{ pollId: string; showAnswer: boolean }>(PUBLISH_POLL);

  const [room, setRoom] = useState<RoomData | null>(null);
  const [roomErr, setRoomErr] = useState('');
  const [staff, setStaff] = useState<StaffData | null>(null);
  const [staffErr, setStaffErr] = useState('');
  const [openMat, setOpenMat] = useState(false);
  const [openQuiz, setOpenQuiz] = useState(false);
  const [asked, setAsked] = useState<Asked[]>(() => {
    try { return JSON.parse(sessionStorage.getItem(ASKED_KEY) || '[]'); } catch { return []; }
  });
  const [saving, setSaving] = useState(false);
  const [saveMsg, setSaveMsg] = useState('');
  const matRoot = useRef<ReactDOM.Root | null>(null);
  const quizRoot = useRef<ReactDOM.Root | null>(null);

  const loadRoom = useCallback(() => {
    setRoomErr('');
    if (!roomUrl) { setRoom({ ok: false }); return; }
    getJson<RoomData>(roomUrl).then((d) => setRoom(d?.ok ? d : { ok: false })).catch(() => setRoom({ ok: false }));
  }, [roomUrl]);
  const loadStaff = useCallback(() => {
    setStaffErr('');
    if (!staffUrl) { setStaffErr('Brak dostępu do testów SZO w tej sali.'); return; }
    getJson<StaffData>(staffUrl)
      .then((d) => (d?.ok ? setStaff(d) : setStaffErr('SZO nie zwróciło testów dla tej sali.')))
      .catch(() => setStaffErr('Nie udało się pobrać testów z SZO.'));
  }, [staffUrl]);

  useEffect(() => { if (me?.userId && meta) loadRoom(); }, [me?.userId, !!meta, roomUrl]);
  useEffect(() => { if (isMod && room?.ok && !staff) loadStaff(); }, [isMod, room?.ok, staffUrl]);
  useEffect(() => { sessionStorage.setItem(ASKED_KEY, JSON.stringify(asked)); }, [asked]);

  const fromSzo = !!room?.ok;

  const ask = (testId: number, q: Question) => {
    if (!createPoll) return;
    const prefix = `feer-${q.id}-${Date.now().toString(36)}`;
    const answers = q.options.map((o) => label(o.label));
    const correct = q.options.filter((o) => o.correct);
    const quiz = q.type === 'single' && correct.length === 1;
    createPoll({
      variables: {
        pollId: prefix, pollType: 'CUSTOM', secretPoll: false, question: q.prompt.slice(0, 500),
        multipleResponse: q.type === 'multi', quiz, answers, correctAnswer: quiz ? label(correct[0].label) : null,
      },
    });
    setSaveMsg('');
    setAsked((a) => [...a.filter((x) => !(x.testId === testId && x.question.id === q.id)), { prefix, testId, question: q }]);
  };

  const ourPolls = polls.filter((p) => asked.some((a) => p.pollId.startsWith(a.prefix + '/')));
  const current = ourPolls[0] || null;

  const save = async (testId: number) => {
    if (!staff?.save) return;
    const answers = asked.filter((a) => a.testId === testId).map((a) => {
      const poll = polls.find((p) => p.pollId.startsWith(a.prefix + '/'));
      const rows = poll ? pollUsers.filter((u) => u.pollId === poll.pollId && u.responded) : [];
      return {
        question_id: a.question.id,
        responses: rows.map((u) => ({
          ext_id: u.user?.extId || '',
          option_ids: (u.optionIds || []).map((i) => a.question.options[i]?.id).filter(Boolean),
        })),
      };
    });
    setSaving(true); setSaveMsg('');
    try {
      const r = await fetch(staff.save, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: JSON.stringify({ test_id: testId, answers }) });
      const d = await r.json();
      if (!d.ok) throw new Error(d.error || String(r.status));
      setSaveMsg(`Zapisano w SZO: ${d.saved} os. (${d.questions} pyt.)${d.unknown ? `. Bez konta w panelu kursanta, niezapisane: ${d.unknown}` : ''}.`);
    } catch (e: any) {
      setSaveMsg(`Nie zapisano: ${e?.message || 'błąd połączenia z SZO'}.`);
    }
    setSaving(false);
  };

  const upload = (blob: Blob, mimeType: string, filename: string) => {
    api.serverCommands.presentation.upload({ content: { blob }, mimeType, filename });
  };

  const matEl = (
    <MaterialsPanel room={room} error={roomErr} canPresent={isPresenter} onUpload={upload}
      onReload={loadRoom} onClose={() => setOpenMat(false)} />
  );
  const quizEl = (
    <QuizPanel staff={staff} error={staffErr} isPresenter={isPresenter} current={current} asked={asked}
      saveMsg={saveMsg} saving={saving} onAsk={ask}
      onPublish={(pollId) => publishPoll && publishPoll({ variables: { pollId, showAnswer: true } })}
      onSave={save} onReload={loadStaff} onClose={() => setOpenQuiz(false)} />
  );

  useEffect(() => {
    if (!fromSzo) { api.setNavBarItems([]); return; }
    const items = [
      new NavBarButton({
        label: 'Materiały lekcji', icon: 'file', tooltip: 'Materiały grupy z SZO', disabled: false,
        position: NavBarItemPosition.RIGHT, hasSeparator: true, dataTest: 'feer-lekcja-mat',
        onClick: () => setOpenMat((v) => !v),
      }),
    ];
    if (isMod) {
      items.push(new NavBarButton({
        label: 'Szybki test', icon: 'polling', tooltip: 'Pytania z testów SZO jako quiz BBB', disabled: false,
        position: NavBarItemPosition.RIGHT, hasSeparator: false, dataTest: 'feer-lekcja-quiz',
        onClick: () => setOpenQuiz((v) => !v),
      }));
    }
    api.setNavBarItems(items);
  }, [fromSzo, isMod]);

  useEffect(() => {
    const wins: FloatingWindow[] = [];
    const mk = (left: number, ref: React.MutableRefObject<ReactDOM.Root | null>, el: React.ReactElement, test: string) => new FloatingWindow({
      top: 70, left, movable: true, backgroundColor: '#ffffff', boxShadow: '0 4px 16px rgba(0,0,0,0.25)', zIndex: 1000, dataTest: test,
      contentFunction: (node: HTMLElement) => { const r = ReactDOM.createRoot(node); ref.current = r; r.render(el); return r; },
    });
    if (fromSzo && openMat) wins.push(mk(60, matRoot, matEl, 'feer-lekcja-mat-win')); else matRoot.current = null;
    if (fromSzo && isMod && openQuiz) wins.push(mk(520, quizRoot, quizEl, 'feer-lekcja-quiz-win')); else quizRoot.current = null;
    api.setFloatingWindows(wins);
  }, [fromSzo, isMod, openMat, openQuiz]);

  useEffect(() => { matRoot.current?.render(matEl); });
  useEffect(() => { quizRoot.current?.render(quizEl); });

  return <></>;
}
