// Stage only inference weights used by the local gallery. Integrity of the
// source package is pinned by npm ci. No remote model access at runtime.
import { copyFile, mkdir } from 'node:fs/promises';

const source = 'node_modules/@vladmandic/face-api';
const output = 'public/face-models';
await mkdir(output, {recursive: true});
for (const model of ['ssd_mobilenetv1_model', 'face_landmark_68_tiny_model', 'face_recognition_model']) {
    for (const suffix of ['.bin', '-weights_manifest.json']) {
        await copyFile(source + '/model/' + model + suffix, output + '/' + model + suffix);
    }
}
await copyFile(source + '/LICENSE', output + '/LICENSE');
