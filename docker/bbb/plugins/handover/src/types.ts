export type Leader = 'A' | 'B';

export interface Block {
  leader: Leader;
  slide: number | null;
  minutes: number;
}

export interface HandoverState {
  aId: string;
  bId: string;
  blocks: Block[];
  idx: number;
  leaderId: string;
  slide: number | null;
  startedAt: number;
  minutes: number;
  seq: number;
}

export interface Person {
  userId: string;
  name: string;
}
