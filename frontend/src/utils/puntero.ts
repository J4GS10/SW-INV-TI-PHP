/**
 * Whether the person uses a mouse or a physical keyboard scanner (a PC), not a touch screen. On a phone, focusing a field
 * on open raises the on-screen keyboard over the camera or the form: there it waits for the person to tap.
 */
export const punteroFino = (): boolean =>
  typeof window === 'undefined' || typeof window.matchMedia !== 'function' || !window.matchMedia('(pointer: coarse)').matches;
