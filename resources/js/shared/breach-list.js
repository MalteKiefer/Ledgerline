// Stream a local Pwned Passwords SHA1:count export. Never send hash prefixes.
export async function scanBreachList(file, targets, active) {
    const reader = file.stream().pipeThrough(new TextDecoderStream()).getReader();
    const counts = new Map();
    let tail = '', rows = 0;
    try {
        for (;;) {
            const { value, done } = await reader.read();
            if (!active()) throw new Error('Vault locked');
            const lines = (tail + (value || '')).split('\n');
            tail = done ? '' : lines.pop();
            if (tail.length > 64) throw new Error('Invalid hash list');
            for (const raw of lines) {
                const line = raw.trim();
                if (!line) continue;
                if (!/^[a-f0-9]{40}:[1-9]\d{0,14}$/i.test(line)) throw new Error('Invalid hash list');
                const hash = line.slice(0, 40).toUpperCase();
                if (targets.has(hash)) counts.set(hash, Number(line.slice(41)));
                rows++;
            }
            if (done) break;
        }
    } finally { await reader.cancel(); }
    if (!rows) throw new Error('Empty hash list');
    return counts;
}
