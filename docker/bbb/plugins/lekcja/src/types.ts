export interface Material {
  id: number;
  title: string;
  type: string;
  desc: string;
  url: string;
  file: string;
  fileName: string;
  lesson: boolean;
  date: string;
}

export interface RoomData {
  ok: boolean;
  course?: string;
  lesson?: { id: number; date: string; from: string; topic: string } | null;
  materials?: Material[];
}

export interface Option { id: number; label: string; correct: boolean }
export interface Question { id: number; type: 'single' | 'multi'; prompt: string; points: number; options: Option[] }
export interface Test { id: number; title: string; questions: Question[] }

export interface StaffData {
  ok: boolean;
  tests?: Test[];
  save?: string;
}

export interface PollRow { pollId: string; questionText: string; numResponders: number; published: boolean; ended: boolean }
export interface PollUserRow { pollId: string; optionIds: number[] | null; responded: boolean; user: { extId: string; name: string } | null }

/** Pytanie zadane w BBB: pollId (prefiks) → pytanie testu, kolejność wariantów jak w ankiecie. */
export interface Asked { prefix: string; testId: number; question: Question }

export const CSS = `
.fl{font:14px/1.4 system-ui,sans-serif;color:#1a1a1a;padding:16px;width:440px;max-height:70vh;overflow:auto}
.fl h2{font-size:16px;margin:0 0 4px}
.fl h3{font-size:14px;margin:14px 0 6px}
.fl p{margin:4px 0}
.fl ul{list-style:none;margin:0;padding:0}
.fl li{border-bottom:1px solid #d0d0d0;padding:8px 0}
.fl a{color:#0b4fc8;font-weight:600}
.fl label{display:block;font-weight:600;margin:8px 0 4px}
.fl select{font:inherit;padding:4px 6px;border:1px solid #6b6b6b;border-radius:4px;background:#fff;color:#1a1a1a;max-width:100%}
.fl .row{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
.fl button{font:inherit;padding:5px 10px;border-radius:4px;border:1px solid #1E6DFF;background:#fff;color:#0b4fc8;cursor:pointer}
.fl button.primary{background:#1E6DFF;color:#fff;font-weight:700}
.fl button:disabled{opacity:.5;cursor:not-allowed}
.fl :focus-visible{outline:3px solid #0b4fc8;outline-offset:2px}
.fl .hint{color:#4a4a4a;font-size:13px}
.fl .tag{display:inline-block;font-size:12px;background:#e8f0ff;color:#0b3d99;border-radius:3px;padding:0 5px;margin-left:6px}
.fl .err{color:#b00020;font-weight:600}
.fl .ok{color:#0a6b2d;font-weight:600}
`;
