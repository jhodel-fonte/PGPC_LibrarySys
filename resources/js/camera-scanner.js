// The SVG and video share the source dimensions and centered "contain" scaling.
export class CameraScanner {
    constructor(video, overlay, detector) {
        this.video = video;
        this.overlay = overlay;
        // Alpine must not proxy the detector: its private fields require the original instance.
        this.detector = Object.freeze(detector);
        this.isScanning = false;
        this.cancelled = false;
        this.stream = null;
        this.timer = null;
    }

    async start(onSuccess, onEmpty, onError) {
        try {
            this.stream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
            });
            if (this.cancelled) { this.stop(); return; }
            this.video.srcObject = this.stream;
            await this.video.play();
            if (this.cancelled) { this.stop(); return; }
            this.isScanning = true;
            const scan = async () => {
                if (!this.isScanning) return;
                try {
                    if (this.video.readyState >= 2) {
                        const codes = await this.detector.detect(this.video);
                        if (!this.isScanning) return;
                        this.draw(codes);
                        if (codes.length) codes.forEach(code => onSuccess(code.rawValue));
                        else onEmpty();
                    }
                } catch (error) {
                    if (!this.isScanning) return;
                    this.stop();
                    onError(error);
                    return;
                }
                if (this.isScanning) this.timer = setTimeout(scan, 80);
            };
            scan();
        } catch (error) {
            this.stop();
            throw error;
        }
    }

    draw(codes) {
        this.overlay.setAttribute('viewBox', `0 0 ${this.video.videoWidth} ${this.video.videoHeight}`);
        this.overlay.replaceChildren();
        for (const code of codes) {
            const polygon = document.createElementNS('http://www.w3.org/2000/svg', 'polygon');
            polygon.setAttribute('points', code.cornerPoints.map(point => `${point.x},${point.y}`).join(' '));
            polygon.setAttribute('fill', 'none');
            polygon.setAttribute('stroke', '#FCC719');
            polygon.setAttribute('stroke-width', '3');
            polygon.setAttribute('stroke-linejoin', 'round');
            polygon.setAttribute('vector-effect', 'non-scaling-stroke');
            this.overlay.append(polygon);
        }
    }

    stop() {
        this.cancelled = true;
        this.isScanning = false;
        clearTimeout(this.timer);
        this.stream?.getTracks().forEach(track => track.stop());
        this.stream = null;
        this.video.pause();
        this.video.srcObject = null;
        this.overlay.replaceChildren();
    }
}
