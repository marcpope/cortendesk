import { RdApp } from './app';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import * as common from './common';

describe('integrated popover layout', () => {
  it('keeps the combined controls menu bounded and scrollable inside the viewport', () => {
    const css = readFileSync(new URL('./app.css', import.meta.url), 'utf8');
    const popovers = [...css.matchAll(/(?:^|\n)\.rd-pop\s*\{([^}]*)\}/gs)].map((match) => match[1] ?? '');
    const popover = popovers.find((body) => body.includes('position: fixed')) ?? '';

    expect(popover).toMatch(/max-height:\s*calc\(100vh\s*-\s*20px\)/);
    expect(popover).toMatch(/box-sizing:\s*border-box/);
    expect(popover).toMatch(/overflow-y:\s*auto/);
    expect(popover).toMatch(/overscroll-behavior:\s*contain/);
  });

  it('limits a top-toolbar popover to the height remaining below its anchor', () => {
    const placePopover = (common as unknown as {
      placePopover?: (
        anchor: { left: number; top: number; bottom: number; width: number },
        popover: { width: number; height: number },
        viewport: { width: number; height: number },
        preferAbove?: boolean,
      ) => { top: number; maxHeight: number };
    }).placePopover;

    expect(placePopover).toBeTypeOf('function');
    const placement = placePopover!(
      { left: 500, top: 8, bottom: 44, width: 32 },
      { width: 320, height: 508 },
      { width: 756, height: 419 },
    );

    expect(placement).toMatchObject({ top: 54, maxHeight: 357 });
    expect(placement.top + Math.min(508, placement.maxHeight)).toBeLessThanOrEqual(411);
  });
});

describe('scrollbars around a scaled remote screen', () => {
  const sync = (surface: { width: number; height: number }, client = 1920) => {
    const props: Record<string, string> = {};
    const app = Object.create(RdApp.prototype) as any;
    app.videoEl = { hidden: true };
    app.canvas = { getBoundingClientRect: () => surface };
    app.el = {
      screen: { offsetWidth: 1920, offsetHeight: 1080, clientWidth: client, style: { overflow: '' } },
      viewport: { style: { setProperty: (k: string, v: string) => { props[k] = v; } } },
    };
    app.syncScrollbars();
    return { overflow: app.el.screen.style.overflow, inset: props['--rd-scrollbar'] };
  };

  it('shows none for a remote as large as the local screen, rounding included', () => {
    expect(sync({ width: 1920, height: 1080 })).toEqual({ overflow: 'hidden', inset: '0px' });
    expect(sync({ width: 1920.45, height: 1080.8 }).overflow).toBe('hidden');
  });

  it('scrolls a larger remote and keeps the edge strip beside the scrollbar', () => {
    expect(sync({ width: 2560, height: 1440 }, 1905)).toEqual({ overflow: '', inset: '15px' });
    expect(sync({ width: 1920, height: 1200 }).overflow).toBe('');
  });
});
