import { test } from 'node:test';
import assert from 'node:assert/strict';
import { CameraScanner } from '../../resources/js/camera-scanner.js';

function fixture(detector = { detect: async () => [] }) {
    const video = { videoWidth: 1280, videoHeight: 720, readyState: 2, play: async () => {}, pause() {} };
    const overlay = {
        attributes: {}, children: [],
        setAttribute(key, value) { this.attributes[key] = value; },
        replaceChildren() { this.children = []; },
        append(child) { this.children.push(child); },
    };
    return { scanner: new CameraScanner(video, overlay, detector), video, overlay };
}

function globalValue(t, name, value) {
    const original = Object.getOwnPropertyDescriptor(globalThis, name);
    Object.defineProperty(globalThis, name, { configurable: true, value });
    t.after(() => {
        if (original) Object.defineProperty(globalThis, name, original);
        else delete globalThis[name];
    });
}

test('tracking uses source dimensions and corners, clears boxes when the code leaves', t => {
    globalValue(t, 'document', { createElementNS: () => ({ attributes: {}, setAttribute(key, value) { this.attributes[key] = value; } }) });
    const { scanner, overlay } = fixture();
    scanner.draw([{ cornerPoints: [{ x: 100, y: 120 }, { x: 400, y: 100 }, { x: 410, y: 410 }, { x: 110, y: 420 }] }]);
    assert.equal(overlay.attributes.viewBox, '0 0 1280 720');
    assert.equal(overlay.children[0].attributes.points, '100,120 400,100 410,410 110,420');
    assert.equal(overlay.children[0].attributes['vector-effect'], 'non-scaling-stroke');
    scanner.draw([]);
    assert.equal(overlay.children.length, 0);
});

test('closing while permission is pending releases the late camera stream', async t => {
    let grant;
    let stopped = 0;
    globalValue(t, 'navigator', { mediaDevices: { getUserMedia: () => new Promise(resolve => { grant = resolve; }) } });
    const { scanner, video } = fixture();
    const starting = scanner.start(() => assert.fail('Unexpected scan'), () => {}, () => {});
    scanner.stop();
    grant({ getTracks: () => [{ stop() { stopped++; } }] });
    await starting;
    assert.equal(stopped, 1);
    assert.equal(scanner.isScanning, false);
    assert.equal(video.srcObject, null);
});

test('a detection error releases the camera and reports the failure', async t => {
    let stopped = 0;
    globalValue(t, 'navigator', { mediaDevices: { getUserMedia: async () => ({ getTracks: () => [{ stop() { stopped++; } }] }) } });
    const error = new Error('WASM failed');
    const { scanner, video } = fixture({ detect: async () => { throw error; } });
    const reported = new Promise(resolve => scanner.start(() => {}, () => {}, resolve));
    assert.equal(await reported, error);
    assert.equal(stopped, 1);
    assert.equal(scanner.isScanning, false);
    assert.equal(video.srcObject, null);
});

test('an in-flight detection cannot dispatch a code after close', async t => {
    let finish;
    globalValue(t, 'navigator', { mediaDevices: { getUserMedia: async () => ({ getTracks: () => [{ stop() {} }] }) } });
    const { scanner, overlay } = fixture({ detect: () => new Promise(resolve => { finish = resolve; }) });
    await scanner.start(() => assert.fail('Stale scan'), () => {}, () => {});
    scanner.stop();
    finish([{ rawValue: 'STALE' }]);
    await Promise.resolve();
    assert.equal(overlay.children.length, 0);
    assert.equal(scanner.isScanning, false);
});
