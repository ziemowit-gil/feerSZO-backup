import * as React from 'react';
import { useEffect, useRef, useState } from 'react';
import * as ReactDOM from 'react-dom/client';
import {
  BbbPluginSdk,
  PluginApi,
  NavBarButton,
  NavBarInfo,
  NavBarItemPosition,
  OptionsDropdownOption,
  OptionsDropdownSeparator,
  FloatingWindow,
  DataChannelTypes,
  DataChannelPushEntryFunctionUserRole,
  NotificationTypeUiCommand,
} from 'bigbluebutton-html-plugin-sdk';
import { Block, HandoverState, Person } from './types';
import Panel from './panel';

const CHANNEL = 'handover-state';

const SET_PRESENTER = `mutation FeerSetPresenter($userId: String!) {
  userSetPresenter(userId: $userId)
}`;
const SET_WB_ACCESS = `mutation FeerWbAccess($userIds: [String]!, $allUsers: Boolean!, $access: Boolean!) {
  userSetWhiteboardWriteAccess(userIds: $userIds, allUsers: $allUsers, whiteboardWriteAccess: $access)
}`;
const SET_PAGE = `mutation FeerSetPage($presentationId: String!, $pageId: String!) {
  presentationSetPage(presentationId: $presentationId, pageId: $pageId)
}`;
const PAGES = `subscription FeerPages {
  pres_page { pageId num presentationId }
}`;

interface PageRow { pageId: string; num: number; presentationId: string }

function fmt(ms: number): string {
  const neg = ms < 0;
  const s = Math.floor(Math.abs(ms) / 1000);
  const t = `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
  return neg ? `+${t} po czasie` : t;
}

export default function HandoverPlugin({ pluginUuid }: { pluginUuid: string }): React.ReactElement {
  BbbPluginSdk.initialize(pluginUuid);
  const api: PluginApi = BbbPluginSdk.getPluginApi(pluginUuid);

  const me = api.useCurrentUser()?.data;
  const users = api.useUsersBasicInfo()?.data?.user || [];
  const voices = api.useTalkingIndicator()?.data || [];
  const pres = api.useCurrentPresentation()?.data;
  const settings: any = api.usePluginSettings()?.data;
  const defMinutes = Number(settings?.blockMinutes) || 15;
  const channel = api.useDataChannel<HandoverState>(CHANNEL, DataChannelTypes.LATEST_ITEM);
  const state: HandoverState | null = channel.data?.data?.[0]?.payloadJson || null;
  const pages: PageRow[] = (api.useCustomSubscription<{ pres_page: PageRow[] }>(PAGES)?.data as any)?.pres_page || [];

  const [setPresenter] = api.useCustomMutation<{ userId: string }>(SET_PRESENTER);
  const [setWbAccess] = api.useCustomMutation<{ userIds: string[]; allUsers: boolean; access: boolean }>(SET_WB_ACCESS);
  const [setPage] = api.useCustomMutation<{ presentationId: string; pageId: string }>(SET_PAGE);

  const isMod = me?.role === 'MODERATOR';
  const [now, setNow] = useState(Date.now());
  const [open, setOpen] = useState(false);
  const fwRoot = useRef<ReactDOM.Root | null>(null);
  const appliedSeq = useRef<number>(-1);
  const grantedFor = useRef<string>('');

  const mods: Person[] = users.filter((u) => u.isModerator && !u.bot).map((u) => ({ userId: u.userId, name: u.name }));
  const nameOf = (id?: string) => users.find((u) => u.userId === id)?.name || '—';
  const presenter = users.find((u) => u.presenter);
  const aId = state?.aId && mods.some((m) => m.userId === state.aId) ? state.aId : mods[0]?.userId;
  const bId = state?.bId && mods.some((m) => m.userId === state.bId) ? state.bId : mods.find((m) => m.userId !== aId)?.userId;
  const pairOk = !!aId && !!bId && aId !== bId;

  const nextTarget = (): { leaderId: string; slide: number | null; minutes: number; idx: number; last: boolean } | null => {
    if (!pairOk) return null;
    const blocks = state?.blocks || [];
    if (blocks.length) {
      const idx = (state?.idx ?? -1) + 1;
      if (idx < blocks.length) {
        const b = blocks[idx];
        return { leaderId: b.leader === 'A' ? aId : bId, slide: b.slide, minutes: b.minutes || defMinutes, idx, last: false };
      }
    }
    const cur = presenter?.userId === aId || presenter?.userId === bId ? presenter.userId : state?.leaderId;
    return { leaderId: cur === aId ? bId : aId, slide: null, minutes: defMinutes, idx: state?.idx ?? -1, last: blocks.length > 0 };
  };

  const push = (s: HandoverState) => {
    channel.pushEntry(s, { receivers: [{ role: DataChannelPushEntryFunctionUserRole.MODERATOR }] });
  };

  const grantPartner = (leaderId: string) => {
    const partner = leaderId === aId ? bId : aId;
    if (!partner || !setWbAccess) return;
    setTimeout(() => setWbAccess({ variables: { userIds: [partner], allUsers: false, access: true } }), 1200);
  };

  const handover = (startFrom?: { a: string; b: string; blocks: Block[] }) => {
    if (!setPresenter) return;
    let t;
    let pairA = aId;
    let pairB = bId;
    let blocks = state?.blocks || [];
    if (startFrom) {
      pairA = startFrom.a; pairB = startFrom.b; blocks = startFrom.blocks;
      const b = blocks[0];
      t = b
        ? { leaderId: b.leader === 'A' ? pairA : pairB, slide: b.slide, minutes: b.minutes || defMinutes, idx: 0, last: false }
        : { leaderId: pairA, slide: null as number | null, minutes: defMinutes, idx: -1, last: false };
    } else {
      t = nextTarget();
    }
    if (!t || !pairA || !pairB) return;
    setPresenter({ variables: { userId: t.leaderId } });
    const partner = t.leaderId === pairA ? pairB : pairA;
    if (setWbAccess) setTimeout(() => setWbAccess({ variables: { userIds: [partner], allUsers: false, access: true } }), 1200);
    push({
      aId: pairA, bId: pairB, blocks, idx: t.idx, leaderId: t.leaderId, slide: t.slide,
      startedAt: Date.now(), minutes: t.minutes, seq: (state?.seq || 0) + 1,
    });
    api.uiCommands.notification.send({
      message: t.last ? 'Plan bloków się skończył, przełączam A ↔ B' : `Prowadzi teraz: ${nameOf(t.leaderId)}`,
      icon: 'presentation',
      type: t.last ? NotificationTypeUiCommand.WARNING : NotificationTypeUiCommand.INFO,
      small: true,
    });
  };

  const handoverRef = useRef(handover);
  handoverRef.current = handover;

  useEffect(() => {
    if (!isMod) return undefined;
    const t = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(t);
  }, [isMod]);

  // Klient prezentera: slajd startowy bloku.
  useEffect(() => {
    if (!me?.presenter || !state || state.leaderId !== me.userId || !state.slide || !setPage) return;
    if (appliedSeq.current === state.seq || !pres?.presentationId) return;
    const page = pages.find((p) => p.presentationId === pres.presentationId && p.num === state.slide);
    if (!page) return;
    appliedSeq.current = state.seq;
    if (pres.currentPage?.num !== state.slide) {
      setPage({ variables: { presentationId: pres.presentationId, pageId: page.pageId } });
    }
  }, [me?.presenter, me?.userId, state?.seq, pages.length, pres?.presentationId, !!setPage]);

  // Klient prezentera z pary: partner zawsze może pisać na tablicy.
  useEffect(() => {
    if (!me?.presenter || !pairOk || (me.userId !== aId && me.userId !== bId)) {
      if (!me?.presenter) grantedFor.current = '';
      return;
    }
    const key = `${me.userId}:${aId}:${bId}`;
    if (grantedFor.current === key || !setWbAccess) return;
    grantedFor.current = key;
    grantPartner(me.userId);
  }, [me?.presenter, me?.userId, aId, bId, !!setWbAccess]);

  const talking = voices.filter((v) => v.talking && !v.muted).map((v) => nameOf(v.userId));
  const leaderName = presenter?.name || '—';
  const timer = state && state.startedAt ? fmt(state.startedAt + state.minutes * 60000 - now) : null;
  const blockNo = state && state.idx >= 0 && state.blocks.length ? ` (blok ${state.idx + 1}/${state.blocks.length})` : '';
  const info = `Prowadzi: ${leaderName}${blockNo}${timer ? ` · do zmiany ${timer}` : ''} · mówi: ${talking.join(', ') || '—'}`;
  const nt = isMod ? nextTarget() : null;
  const tip = nt ? `Prezenterem zostanie: ${nameOf(nt.leaderId)}${nt.slide ? `, slajd ${nt.slide}` : ''}` : 'Potrzeba dwóch moderatorów';

  useEffect(() => {
    if (!isMod) { api.setNavBarItems([]); return; }
    api.setNavBarItems([
      new NavBarInfo({ label: info, position: NavBarItemPosition.CENTER, hasSeparator: false, dataTest: 'feer-handover-info' }),
      new NavBarButton({
        label: 'Przełącz prowadzącego',
        icon: 'presentation',
        tooltip: tip,
        disabled: !nt,
        position: NavBarItemPosition.RIGHT,
        hasSeparator: true,
        dataTest: 'feer-handover-btn',
        onClick: () => handoverRef.current(),
      }),
    ]);
  }, [isMod, info, tip, !!nt]);

  useEffect(() => {
    if (!isMod) { api.setOptionsDropdownItems([]); return; }
    api.setOptionsDropdownItems([
      new OptionsDropdownSeparator(),
      new OptionsDropdownOption({
        label: open ? 'Ukryj: prowadzący i plan bloków' : 'Prowadzący i plan bloków',
        icon: 'presentation',
        onClick: () => setOpen((v) => !v),
      }),
    ]);
  }, [isMod, open]);

  const panel = (
    <Panel
      mods={mods}
      aId={aId || ''}
      bId={bId || ''}
      blocks={state?.blocks || []}
      defMinutes={defMinutes}
      onClose={() => setOpen(false)}
      onSave={(a, b, blocks) => push({
        aId: a, bId: b, blocks, idx: -1, leaderId: state?.leaderId || '', slide: null,
        startedAt: state?.startedAt || 0, minutes: state?.minutes || defMinutes, seq: (state?.seq || 0) + 1,
      })}
      onStart={(a, b, blocks) => { handoverRef.current({ a, b, blocks }); setOpen(false); }}
    />
  );

  useEffect(() => {
    if (isMod && open) {
      api.setFloatingWindows([
        new FloatingWindow({
          top: 70, left: 70, movable: true, backgroundColor: '#ffffff',
          boxShadow: '0 4px 16px rgba(0,0,0,0.25)', zIndex: 1000, dataTest: 'feer-handover-panel',
          contentFunction: (el: HTMLElement) => {
            const root = ReactDOM.createRoot(el);
            fwRoot.current = root;
            root.render(panel);
            return root;
          },
        }),
      ]);
    } else {
      api.setFloatingWindows([]);
      fwRoot.current = null;
    }
  }, [isMod, open]);

  useEffect(() => {
    if (open && fwRoot.current) fwRoot.current.render(panel);
  }, [open, mods.map((m) => m.userId + m.name).join(','), state?.seq, aId, bId]);

  return <></>;
}
