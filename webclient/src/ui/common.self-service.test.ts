import { describe, expect, it, vi } from 'vitest';
import { buildSessionConfig, terminalBlocked, type RdGlobalConfig } from './common';
import { fetchAddressBookHash } from '../worker/address-book';
import { WorkerHost } from '../worker/session.worker';

// Self-service page (/my): unattended sign-in through the page's session, and
// no remote terminal.
const g: RdGlobalConfig = {
  peerId: '123456789',
  serverKeyB64: 'k',
  wsIdUrl: 'wss://rd.example/ws/id',
  wsRelayUrl: 'wss://rd.example/ws/relay',
  myId: 'web-self-1',
  myName: 'staff@example.org',
  addressBook: { url: '/my/password', csrfToken: '', available: true, session: 'sess-key' },
  policy: { terminal: false, lockAfterSessionEnd: true },
};

describe('self-service session config', () => {
  it('carries the session key to the password lookup', () => {
    expect(buildSessionConfig(g, '123456789', '').addressBook).toEqual({
      url: '/my/password',
      csrfToken: '',
      session: 'sess-key',
    });
  });

  it('marks every connection as terminal-blocked and refuses a terminal one', () => {
    expect(terminalBlocked(g)).toBe(true);
    expect(buildSessionConfig(g, '123456789', '').blockTerminal).toBe(true);
    expect(buildSessionConfig(g, '123456789', '', 'ab'.repeat(32), 'fileTransfer').blockTerminal).toBe(true);
    expect(() => buildSessionConfig(g, '123456789', '', 'ab'.repeat(32), 'terminal')).toThrow();
  });

  it('leaves the console web client alone', () => {
    const plain: RdGlobalConfig = { ...g, policy: undefined };
    expect(terminalBlocked(plain)).toBe(false);
    expect(buildSessionConfig(plain, '123456789', '').blockTerminal).toBeUndefined();
    expect(() => buildSessionConfig(plain, '123456789', '', 'ab'.repeat(32), 'terminal')).not.toThrow();
  });

  it('posts the session key in the body', async () => {
    const fetchImpl = vi.fn(async () => new Response(JSON.stringify({ hash: 'ab'.repeat(32) }), { status: 200 }));
    await fetchAddressBookHash({ url: '/my/password', csrfToken: '', session: 'sess-key' }, '123456789', 'salt', fetchImpl as unknown as typeof fetch);
    const init = (fetchImpl.mock.calls[0] as unknown as [string, RequestInit])[1];
    expect(JSON.parse(String(init.body))).toEqual({ id: '123456789', salt: 'salt', session: 'sess-key' });
  });
});

describe('self-service worker', () => {
  it('never opens a terminal connection once a config blocks it', () => {
    const host = new WorkerHost({ post: () => undefined } as never);
    const connect = vi.spyOn(host as unknown as { connect: (...a: unknown[]) => Promise<void> }, 'connect')
      .mockImplementation(async () => undefined);
    const config = buildSessionConfig(g, '123456789', '', 'ab'.repeat(32), 'fileTransfer');
    host.handle({ c: 'connectFile', config });
    expect(connect).toHaveBeenCalledTimes(1);
    host.handle({ c: 'connectTerminal', config: { ...config, connType: 'terminal', blockTerminal: undefined } });
    expect(connect).toHaveBeenCalledTimes(1);
  });
});
