// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest';
import { FilePanel } from './file-panel';

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => { resolve = done; });
  return { promise, resolve };
}

function createPanel() {
  const panel = Object.create(FilePanel.prototype) as any;
  Object.assign(panel, {
    state: 'streaming', jobs: [], conflicts: [], nextId: 1, remotePathValue: '/tmp', sep: '/',
    ops: new Map(), opts: { toast: vi.fn() },
    log: vi.fn(), post: vi.fn(), renderJobs: vi.fn(), saveBlobToDownloads: vi.fn(),
  });
  return panel;
}

function startUpload() {
  const panel = createPanel();
  const read = deferred<ArrayBuffer>();
  const arrayBuffer = vi.fn(() => read.promise);
  const file = { size: 3, lastModified: 0, slice: () => ({ arrayBuffer }) };
  const upload = panel.uploadFiles([{ rel: 'sample.txt', file }]);
  const job = panel.jobs[0];
  panel.post.mockClear();
  const confirm = (offsetBytes = 0) => panel.onEvent({ t: 'ftSendConfirm', id: job.id, skip: false, offsetBytes });
  const ack = () => panel.onEvent({ t: 'ftSent', id: job.id, buffered: 0 });
  return { panel, job, read, arrayBuffer, upload, confirm, ack };
}

async function pendingFinalAck() {
  const transfer = startUpload();
  const { panel, job, confirm, read } = transfer;
  confirm();
  await Promise.resolve();
  const data = new Uint8Array([1, 2, 3]);
  read.resolve(data.buffer);
  await read.promise;
  expect(panel.post.mock.calls).toEqual([[{ c: 'ftBlock', id: job.id, fileNum: 0, data, blkId: 0 }, [data.buffer]]]);
  expect(job.doneBytes).toBe(0);
  panel.post.mockClear();
  return transfer;
}

describe('single-file upload', () => {
  it('ignores a resume at EOF if the upload was replaced before confirmation continued', async () => {
    const { panel, job, upload, confirm } = startUpload();
    confirm(job.totalSize);
    panel.jobs = [{ ...job }];
    await upload;
    expect.soft(panel.post).not.toHaveBeenCalled();
    expect(job.doneBytes).toBe(0);
  });

  it('does not count the last block or send EOF when cancelled while awaiting its ack', async () => {
    const { panel, job, upload } = await pendingFinalAck();
    panel.cancelJob(job);
    await upload;
    expect.soft(panel.post.mock.calls).toEqual([[{ c: 'ftCancel', id: job.id }]]);
    expect(job).toMatchObject({ status: 'cancelled', doneBytes: 0 });
    expect(job.sentWaiter).toBeUndefined();
  });

  it('counts the acknowledged block and sends EOF then done for an active upload', async () => {
    const { panel, job, upload, ack } = await pendingFinalAck();
    ack();
    await upload;
    expect(job).toMatchObject({ status: 'running', doneBytes: 3 });
    expect(job.sentWaiter).toBeUndefined();
    expect(panel.post.mock.calls).toEqual([
      [{ c: 'ftBlock', id: job.id, fileNum: 0, data: new Uint8Array(0), blkId: 0 }],
      [{ c: 'ftDone', id: job.id, fileNum: 1 }],
    ]);
  });

  it('drops a block read that finishes after cancellation', async () => {
    const { panel, job, read, arrayBuffer, upload, confirm, ack } = startUpload();
    confirm();
    await Promise.resolve();
    expect(arrayBuffer).toHaveBeenCalledOnce();
    panel.cancelJob(job);
    read.resolve(new Uint8Array([1, 2, 3]).buffer);
    await read.promise;
    ack(); // Drain any stray send so a regression fails on its output, not a timeout.
    await upload;
    expect.soft(panel.post.mock.calls).toEqual([[{ c: 'ftCancel', id: job.id }]]);
    expect(job).toMatchObject({ status: 'cancelled', doneBytes: 0 });
    expect(job.sentWaiter).toBeUndefined();
  });
});

async function startReceive(folder = false) {
  const panel = createPanel();
  const entry = { kind: folder ? 'dir' : 'file', name: 'résumé.txt', size: 3 };
  await panel.startDownloadOf([entry]);
  const job = panel.jobs[0];
  const list = (...names: string[]) => panel.onEvent({
    t: 'ftDir', dir: { id: job.id, path: '', entries: names.map((name) => ({ ...entry, kind: 'file', name })) },
  });
  return { panel, job, list };
}

async function receive(name: string | string[], folder = false) {
  const transfer = await startReceive(folder);
  transfer.list(...(Array.isArray(name) ? name : [name]));
  return transfer;
}

describe('download listings', () => {
  it.each(['cancelled', 'error', 'done'])('ignores late lists after the download reaches %s', async (status) => {
    const { panel, job, list } = await startReceive(true);
    if (status === 'cancelled') panel.cancelJob(job);
    else if (status === 'error') panel.onFtError(job.id, 0, 'failed');
    else panel.onFtDone(job.id, 0);
    await job.writeChain;
    expect(job.status).toBe(status);
    const before = { ...job };
    panel.renderJobs.mockClear();
    panel.post.mockClear();
    list('late.txt');
    await panel.onFtDigest({ id: job.id, fileNum: 0 });
    panel.onFtBlock({ id: job.id, fileNum: 0, data: new Uint8Array([1]) });
    await job.writeChain;
    expect.soft(job).toEqual(before);
    expect.soft(panel.post).not.toHaveBeenCalled();
    expect(panel.renderJobs).not.toHaveBeenCalled();
  });

  it('keeps the browse listing separate from a cancelled download', async () => {
    const { panel, job, list } = await startReceive(true);
    panel.cancelJob(job);
    panel.el = { remotePath: document.createElement('input') };
    panel.remoteSel = new Set();
    panel.renderRemote = vi.fn();
    panel.updateButtons = vi.fn();
    const entries = [{ kind: 'file', name: 'visible.txt', size: 3 }];
    panel.onEvent({ t: 'ftDir', dir: { id: 0, path: '/home', entries } });
    list('late.txt');
    expect(panel.el.remotePath.value).toBe('/home');
    expect(panel.remoteEntries).toEqual(entries);
    expect(panel.renderRemote).toHaveBeenCalledOnce();
    expect(job.status).toBe('cancelled');
  });

  it('accepts empty, initial and updated lists for the active download', async () => {
    const { panel, job, list } = await startReceive(true);
    panel.sep = '\\';
    list();
    expect(job).toMatchObject({ status: 'starting', remoteFiles: [], fileCount: 0, totalSize: 0 });
    list('sub\\one');
    expect(job).toMatchObject({ status: 'running', remoteFiles: [{ name: 'sub/one' }], fileCount: 1, totalSize: 3 });
    list('sub\\one', 'two');
    expect(job).toMatchObject({ status: 'running', fileCount: 2, totalSize: 6 });
    await panel.onFtDigest({ id: job.id, fileNum: 1 });
    expect(job.currentFile).toBe('two');
    expect(panel.post).toHaveBeenCalledWith({ c: 'ftConfirm', id: job.id, fileNum: 1, skip: false, offsetBlk: 0 });
  });

  it('does not confirm a pending target check after cancellation and a late list', async () => {
    const { panel, job, list } = await receive('first.txt');
    const lookup = deferred<boolean>();
    job.destDir = {};
    panel.localTargetExists = vi.fn().mockReturnValue(lookup.promise);
    panel.post.mockClear();
    const digest = panel.onFtDigest({ id: job.id, fileNum: 0 });
    expect(panel.localTargetExists).toHaveBeenCalledWith(job.destDir, 'first.txt');
    panel.cancelJob(job);
    list('late.txt', 'other.txt');
    lookup.resolve(false);
    await digest;
    expect(panel.post.mock.calls).toEqual([[{ c: 'ftCancel', id: job.id }]]);
    expect(job).toMatchObject({ status: 'cancelled', remoteFiles: [{ name: 'first.txt' }], fileCount: 1, totalSize: 3 });
  });
});

describe('single-file receive', () => {
  it.each(['teardown', 'cancel', 'replacement'])('aborts a late writer and drops queued blocks after %s', async (stop) => {
    const { panel, job, list } = await receive('résumé.txt');
    const writer = { write: vi.fn(), close: vi.fn(), abort: vi.fn() };
    const open = deferred<typeof writer>();
    const opening = deferred<void>();
    job.destDir = {};
    panel.createLocalWritable = () => {
      opening.resolve();
      return open.promise;
    };
    const block = { id: job.id, fileNum: 0, data: new Uint8Array([1]) };
    panel.onFtBlock(block);
    await opening.promise;
    panel.onFtBlock(block);
    if (stop === 'teardown') panel.teardown();
    else if (stop === 'cancel') panel.cancelJob(job);
    else panel.jobs = [{ ...job }];
    list('new.txt');
    open.resolve(writer);
    await job.writeChain;
    expect(writer.abort).toHaveBeenCalledOnce();
    expect(writer.write).not.toHaveBeenCalled();
    expect(writer.close).not.toHaveBeenCalled();
    expect(job.writable).toBeUndefined();
    expect(job).toMatchObject({ doneBytes: 0, remoteFiles: [{ name: 'résumé.txt' }] });
    if (stop === 'replacement') expect(panel.jobs[0].remoteFiles[0].name).toBe('new.txt');
    else expect(job.status).toBe(stop === 'cancel' ? 'cancelled' : 'error');
  });

  it('drops progress and queued completion if the listing now belongs to a replacement', async () => {
    const { panel, job, list } = await receive('old.txt');
    const writing = deferred<void>();
    const written = deferred<void>();
    job.destDir = {};
    const writer = { write: () => { writing.resolve(); return written.promise; }, close: vi.fn(), abort: vi.fn() };
    panel.createLocalWritable = vi.fn().mockResolvedValue(writer);
    panel.onFtBlock({ id: job.id, fileNum: 0, data: new Uint8Array([1]) });
    await writing.promise;
    panel.onFtDone(job.id, 0);
    panel.jobs = [{ ...job, writable: undefined }];
    list('new.txt');
    written.resolve();
    await job.writeChain;
    expect.soft(job.doneBytes).toBe(0);
    expect.soft(writer.close).not.toHaveBeenCalled();
    expect.soft(writer.abort).toHaveBeenCalledOnce();
    expect(panel.opts.toast).not.toHaveBeenCalled();
  });

  it.each(['resolve', 'reject'])('ignores a replaced download’s delayed commit (%s)', async (result) => {
    const { panel, job, list } = await receive('old.txt');
    const commit = deferred<void>();
    job.destDir = {};
    const close = vi.fn(async () => {
      await commit.promise;
      if (result === 'reject') throw new Error('full');
    });
    job.writable = { close };
    panel.post.mockClear();
    panel.onFtDone(job.id, 0);
    await Promise.resolve();
    expect(close).toHaveBeenCalledOnce();
    panel.jobs = [{ ...job }];
    list('new.txt');
    commit.resolve();
    await job.writeChain;
    expect.soft(panel.post).not.toHaveBeenCalled();
    expect.soft(panel.opts.toast).not.toHaveBeenCalled();
    expect(job).toMatchObject({ status: 'running', doneBytes: 0 });
    expect(panel.jobs[0]).toMatchObject({ status: 'running', remoteFiles: [{ name: 'new.txt' }] });
  });
});
