import { describe, expect, it, vi } from 'vitest';
import { FilePanel } from './file-panel';

// Replay the transfer job's file list, not the initial directory listing.
async function receive(name: string, folder = false) {
  const panel = Object.create(FilePanel.prototype) as any;
  Object.assign(panel, {
    state: 'streaming', jobs: [], nextId: 1, remotePathValue: '/tmp', sep: '/',
    log: vi.fn(), post: vi.fn(), renderJobs: vi.fn(), saveBlobToDownloads: vi.fn(),
  });
  const entry = { kind: folder ? 'dir' : 'file', name: 'résumé.txt', size: 3 };
  await panel.startDownloadOf([entry]);
  const job = panel.jobs[0];
  panel.onFtDir({ id: job.id, path: '', entries: [{ ...entry, kind: 'file', name }] });
  return { panel, job };
}

describe('single-file receive', () => {
  it('keeps the selected filename for a blank single-file response through blob download', async () => {
    const { panel, job } = await receive('');
    const data = new Uint8Array([1, 2, 3]);
    panel.onFtBlock({ id: job.id, fileNum: 0, data });
    panel.onFtBlock({ id: job.id, fileNum: 0, data: new Uint8Array() });
    await job.writeChain;
    expect(panel.saveBlobToDownloads).toHaveBeenCalledWith('résumé.txt', [data]);
  });

  it('uses the same selected name for the conflict check and local file', async () => {
    const { panel, job } = await receive('');
    job.destDir = {};
    panel.localTargetExists = vi.fn().mockResolvedValue(false);
    panel.createLocalWritable = vi.fn().mockResolvedValue({ write: vi.fn() });
    await panel.onFtDigest({ id: job.id, fileNum: 0 });
    panel.onFtBlock({ id: job.id, fileNum: 0, data: new Uint8Array([1]) });
    await job.writeChain;
    expect(panel.localTargetExists).toHaveBeenCalledWith(job.destDir, 'résumé.txt');
    expect(panel.createLocalWritable).toHaveBeenCalledWith(job.destDir, 'résumé.txt');
  });

  it('preserves a supplied relative name and does not treat a folder as a file', async () => {
    expect((await receive('sub/other.txt', true)).job.remoteFiles[0].name).toBe('sub/other.txt');
    expect((await receive('', true)).job.remoteFiles[0].name).toBe('');
  });
});
