import type { APIRoute } from 'astro';
import { PRODUCTS } from '../../data/store';

export const GET: APIRoute = () => {
  const prices: Record<string, { name: string; price: number }> = {};
  for (const p of PRODUCTS) prices[p.id] = { name: p.name, price: p.price };
  return new Response(JSON.stringify(prices), {
    headers: { 'Content-Type': 'application/json' }
  });
};
