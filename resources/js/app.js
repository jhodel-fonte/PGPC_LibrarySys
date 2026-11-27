import notificationCenter from './notification-center';
window.notificationCenter = notificationCenter;
import { BarcodeDetector, prepareZXingModule } from 'barcode-detector/ponyfill';
import wasmUrl from 'zxing-wasm/reader/zxing_reader.wasm?url';
import { CameraScanner } from './camera-scanner';
import { saveQrImage } from './qr-image';
window.saveQrImage = saveQrImage;
prepareZXingModule({ overrides: { locateFile: (path, prefix) => path.endsWith('.wasm') ? wasmUrl : prefix + path } });
window.CameraScanner = CameraScanner;
window.PortalBarcodeDetector = BarcodeDetector;

import tallstackui_chart from '../../vendor/tallstackui/tallstackui/src/Components/Chart/alpine.js';

// Expose globally so Alpine x-data="tallstackui_chart(...)" evaluates without race conditions
window.tallstackui_chart = tallstackui_chart;

const registerTallStackChart = () => {
    if (window.Alpine) {
        window.Alpine.data('tallstackui_chart', tallstackui_chart);
    }
};

registerTallStackChart();
document.addEventListener('alpine:init', registerTallStackChart);
document.addEventListener('livewire:navigated', registerTallStackChart);
