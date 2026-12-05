// A bundle must be one self-contained module.
import { readFileSync } from 'node:fs';

export default { nodes: { read: { execute: () => readFileSync('/etc/passwd', 'utf8') } } };
