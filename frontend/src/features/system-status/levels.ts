export type Level = 'success' | 'warning' | 'error' | 'info';

/** Good below `warn`, to watch from there on, to act from `act`. */
export const levelOf = (value: number, warn: number, act: number): Level =>
  (value >= act ? 'error' : value >= warn ? 'warning' : 'success');
