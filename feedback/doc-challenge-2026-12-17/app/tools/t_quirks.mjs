export default async ({ newPage }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/parity');
  const a = await p.ev('return document.compatMode');
  await p.goto('http://127.0.0.1:9200/client');
  return { parity: a, client: await p.ev('return document.compatMode') };
};
