const SECRET_NAME = /pass(word|wd)?|secret|token|api[-_.]?key|private[-_.]?key|credential|webhook/i;
const TOKEN = /\b(pacc|papp|peli|plcn)_[A-Za-z0-9]{16,}|\bBearer\s+[A-Za-z0-9._-]{16,}|-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?(-----END [A-Z ]*PRIVATE KEY-----|$)/g;
export const HIDDEN = "[redacted]";
export const MAX_OUTPUT = 20_000;

/** Masks secret-looking values: object keys, egg variables and `key=value` lines in text. */
export function redact(value: unknown, known: string[] = []): unknown {
  if (typeof value === "string") {
    let text = value.replace(TOKEN, HIDDEN);
    for (const secret of known) text = text.replaceAll(secret, HIDDEN);
    return text.replace(/^([ \t]*["']?[\w.-]*(?:pass(?:word|wd)?|secret|token|api[-_.]?key|private[-_.]?key|webhook)[\w.-]*["']?[ \t]*[=:][ \t]*)(\S.*)$/gim, `$1${HIDDEN}`);
  }
  if (Array.isArray(value)) return value.map((v) => redact(v, known));
  if (!value || typeof value !== "object") return value;

  const obj = value as Record<string, unknown>;
  const secretVariable = typeof obj["env_variable"] === "string" && SECRET_NAME.test(obj["env_variable"]);
  return Object.fromEntries(
    Object.entries(obj).map(([key, v]) => {
      const hide = v !== null && typeof v !== "object" && typeof v !== "boolean" && (SECRET_NAME.test(key) || (secretVariable && /value$/.test(key)));
      return [key, hide ? HIDDEN : redact(v, known)];
    }),
  );
}

export function render(value: unknown, known: string[] = []): string {
  const clean = redact(value, known);
  const text = typeof clean === "string" ? clean : JSON.stringify(clean);
  return text.length > MAX_OUTPUT ? `${text.slice(0, MAX_OUTPUT)}\n[truncated: ${text.length - MAX_OUTPUT} more characters; narrow the request]` : text;
}
