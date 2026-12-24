import { proxy } from '../server/proxy.mjs';
export default function handler(req, res) {
  return proxy(req, res, process.env.SUPPORT_API_BASE_URL);
}
