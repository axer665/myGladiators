/**
 * Draws one replay frame on a 2D canvas. Purely visual: every value comes from replay.frameAt().
 * Placeholder art (D-19): simple shapes until the final visual style is decided.
 */

export const VIEW_WIDTH = 800;
export const VIEW_HEIGHT = 360;

const ARENA_TOP = 150;
const ARENA_BOTTOM = 330;
const SIDE_COLOURS = ['#b3362c', '#2f5f9e'];
const SIDE_LIGHT = ['#e8a49c', '#a9c3e6'];

/** Weapon drawing: length in pixels, style. */
const WEAPONS = {
  gladius: { length: 26, style: 'blade' },
  sword: { length: 28, style: 'blade' },
  twin_swords: { length: 22, style: 'twin' },
  sica: { length: 22, style: 'curved' },
  dagger: { length: 16, style: 'blade' },
  trident: { length: 46, style: 'trident' },
};
const SHIELDS = { murmillo: 'tower', secutor: 'round', thraex: 'small', provocator: 'round' };

/**
 * @param {CanvasRenderingContext2D} ctx
 * @param {ReturnType<ReturnType<typeof import('./replay.js').createReplay>['frameAt']>} frame
 * @param {{ arenaWidth: number, labels: string[] }} options
 */
export function drawFrame(ctx, frame, { arenaWidth, labels }) {
  const sx = (x) => 20 + (x / arenaWidth) * (VIEW_WIDTH - 40);
  const sy = (y) => ARENA_TOP + (y / 100) * (ARENA_BOTTOM - ARENA_TOP);

  drawArena(ctx);

  // Farther fighters (smaller y) first.
  const fighters = [...frame.fighters].sort((a, b) => a.y - b.y);
  for (const fighter of fighters) {
    drawFighter(ctx, fighter, sx(fighter.x), sy(fighter.y));
  }
  for (const projectile of frame.projectiles) {
    drawProjectile(ctx, projectile, sx(projectile.x), sy(projectile.y));
  }
  for (const floater of frame.floaters) {
    const fighter = frame.fighters[floater.f];
    drawFloater(ctx, floater, sx(fighter.x), sy(fighter.y));
  }
  // Status panels: side 0 on the left, side 1 on the right, one row per fighter in lineup order.
  const rows = [0, 0];
  const teamSize = Math.max(1, Math.ceil(frame.fighters.length / 2));
  frame.fighters.forEach((fighter, i) => {
    drawStatusPanel(ctx, fighter, labels[i] ?? fighter.name, fighter.side, rows[fighter.side], teamSize);
    rows[fighter.side] += 1;
  });
  if (frame.result) {
    drawResult(ctx, frame);
  }
}

function drawArena(ctx) {
  ctx.fillStyle = '#efe3c8';
  ctx.fillRect(0, 0, VIEW_WIDTH, VIEW_HEIGHT);
  // Stands.
  ctx.fillStyle = '#c9b48a';
  ctx.fillRect(0, 0, VIEW_WIDTH, ARENA_TOP - 40);
  ctx.fillStyle = '#b39b6e';
  for (let x = 0; x < VIEW_WIDTH; x += 40) {
    ctx.fillRect(x, ARENA_TOP - 58, 30, 6);
  }
  // Wall and sand.
  ctx.fillStyle = '#8c6d46';
  ctx.fillRect(0, ARENA_TOP - 40, VIEW_WIDTH, 12);
  const sand = ctx.createLinearGradient(0, ARENA_TOP - 28, 0, VIEW_HEIGHT);
  sand.addColorStop(0, '#e0c995');
  sand.addColorStop(1, '#d4b77a');
  ctx.fillStyle = sand;
  ctx.fillRect(0, ARENA_TOP - 28, VIEW_WIDTH, VIEW_HEIGHT - ARENA_TOP + 28);
}

function drawFighter(ctx, f, x, y) {
  const scale = 0.85 + ((y - ARENA_TOP) / (ARENA_BOTTOM - ARENA_TOP)) * 0.3;
  const dir = f.facing;
  ctx.save();
  ctx.translate(x, y);
  ctx.scale(scale, scale);

  // Shadow.
  ctx.fillStyle = 'rgba(60, 40, 20, 0.25)';
  ctx.beginPath();
  ctx.ellipse(0, 0, 18, 5, 0, 0, Math.PI * 2);
  ctx.fill();

  if (f.defeated) {
    drawFallen(ctx, f, dir);
    ctx.restore();
    return;
  }

  let tilt = 0;
  if (f.offBalance) {
    tilt = -0.25 * dir;
  } else if (f.windup && f.windup.attack !== 'kick') {
    tilt = -0.12 * dir * f.windup.progress;
  } else if (f.strike) {
    tilt = 0.15 * dir;
  }
  const crouch = f.resting ? 10 : f.stance ? 6 : 0;
  ctx.rotate(tilt);

  const kicking = (f.windup?.attack === 'kick' && f.windup.progress > 0.5) || f.strike?.attack === 'kick';
  // Legs.
  ctx.strokeStyle = '#6b4a2f';
  ctx.lineWidth = 4;
  ctx.lineCap = 'round';
  ctx.beginPath();
  ctx.moveTo(-4 * dir, -22 + crouch);
  ctx.lineTo(-7 * dir, 0);
  ctx.moveTo(4 * dir, -22 + crouch);
  ctx.lineTo(kicking ? 22 * dir : 6 * dir, kicking ? -14 : 0);
  ctx.stroke();

  // Body.
  ctx.fillStyle = SIDE_COLOURS[f.side];
  roundRect(ctx, -9, -46 + crouch, 18, 26, 5);
  ctx.fill();
  // Head and helmet.
  ctx.fillStyle = '#d8a77c';
  ctx.beginPath();
  ctx.arc(0, -54 + crouch, 7, 0, Math.PI * 2);
  ctx.fill();
  ctx.fillStyle = '#8d8d8d';
  ctx.beginPath();
  ctx.arc(0, -56 + crouch, 7.5, Math.PI, Math.PI * 2);
  ctx.fill();
  ctx.fillStyle = SIDE_LIGHT[f.side];
  ctx.fillRect(-1.5, -66 + crouch, 3, 6);

  drawWeapon(ctx, f, dir, crouch);
  drawShield(ctx, f, dir, crouch);

  if (f.spears > 0) {
    ctx.strokeStyle = '#7a5a33';
    ctx.lineWidth = 2;
    for (let i = 0; i < f.spears; i += 1) {
      ctx.beginPath();
      ctx.moveTo((-8 - i * 3) * dir, -10 + crouch);
      ctx.lineTo((-2 - i * 3) * dir, -62 + crouch);
      ctx.stroke();
    }
  }
  if (f.net) {
    drawNet(ctx, -14 * dir, -28 + crouch, 7);
  }
  if (f.immobilized) {
    drawNet(ctx, 0, -32, 26);
  }
  if (f.resting) {
    ctx.fillStyle = '#5b4a36';
    ctx.font = 'bold 11px sans-serif';
    ctx.fillText('z z', 10 * dir - 6, -68);
  }
  ctx.restore();
}

function drawWeapon(ctx, f, dir, crouch) {
  const name = f.windup?.weapon && WEAPONS[f.windup.weapon] ? f.windup.weapon : f.strike?.weapon && WEAPONS[f.strike.weapon] ? f.strike.weapon : f.weapon;
  const weapon = WEAPONS[name] ?? WEAPONS.sword;
  if (f.stance && !f.windup) {
    return; // Weapon tucked behind the shield.
  }
  // Angle: resting low, raised during windup, thrust forward on strike.
  let angle = -0.6;
  if (f.windup && !['kick', 'shield_bash'].includes(f.windup.attack)) {
    angle = -0.6 - 1.6 * f.windup.progress;
  } else if (f.strike && f.strike.attack !== 'kick') {
    angle = 0.2;
  }
  const handX = 10 * dir;
  const handY = -36 + crouch;
  const drawOne = (offsetY) => {
    const ex = handX + Math.cos(angle) * weapon.length * dir;
    const ey = handY + offsetY + Math.sin(angle) * weapon.length;
    ctx.strokeStyle = weapon.style === 'trident' ? '#7a5a33' : '#c7c9cc';
    ctx.lineWidth = weapon.style === 'trident' ? 2.5 : 3;
    ctx.beginPath();
    ctx.moveTo(handX, handY + offsetY);
    if (weapon.style === 'curved') {
      ctx.quadraticCurveTo(handX + weapon.length * 0.6 * dir, handY + offsetY - 4, ex, ey + 6);
    } else {
      ctx.lineTo(ex, ey);
    }
    ctx.stroke();
    if (weapon.style === 'trident') {
      ctx.strokeStyle = '#c7c9cc';
      ctx.lineWidth = 2;
      const px = -Math.sin(angle) * dir;
      const py = Math.cos(angle);
      for (const side of [-5, 0, 5]) {
        ctx.beginPath();
        ctx.moveTo(ex + px * side, ey + py * side);
        ctx.lineTo(ex + px * side + Math.cos(angle) * 8 * dir, ey + py * side + Math.sin(angle) * 8);
        ctx.stroke();
      }
    }
  };
  drawOne(0);
  if (weapon.style === 'twin') {
    drawOne(8);
  }
}

function drawShield(ctx, f, dir, crouch) {
  const shape = SHIELDS[f.className];
  if (!shape) {
    return;
  }
  const forward = f.stance || f.windup?.attack === 'shield_bash' || f.strike?.attack === 'shield_bash';
  const x = (forward ? 14 : 6) * dir;
  const y = -34 + crouch;
  ctx.fillStyle = f.stance ? '#c9a227' : '#a0782e';
  ctx.strokeStyle = '#5e4416';
  ctx.lineWidth = 2;
  ctx.beginPath();
  if (shape === 'tower') {
    roundRect(ctx, x - 6, y - 18, 12, 36, 3);
  } else {
    ctx.arc(x, y, shape === 'small' ? 7 : 10, 0, Math.PI * 2);
  }
  ctx.fill();
  ctx.stroke();
  if (f.stance) {
    ctx.strokeStyle = 'rgba(201, 162, 39, 0.5)';
    ctx.lineWidth = 4;
    ctx.beginPath();
    ctx.arc(x, y, 24, -Math.PI / 2.5, Math.PI / 2.5);
    ctx.stroke();
  }
}

function drawFallen(ctx, f, dir) {
  ctx.fillStyle = SIDE_COLOURS[f.side];
  roundRect(ctx, -24 * dir, -10, 30 * dir, 10, 4);
  ctx.fill();
  ctx.fillStyle = '#d8a77c';
  ctx.beginPath();
  ctx.arc(-30 * dir, -5, 6, 0, Math.PI * 2);
  ctx.fill();
}

function drawNet(ctx, cx, cy, radius) {
  ctx.strokeStyle = 'rgba(90, 70, 40, 0.85)';
  ctx.lineWidth = 1;
  ctx.beginPath();
  ctx.arc(cx, cy, radius, 0, Math.PI * 2);
  for (let i = -radius; i <= radius; i += Math.max(3, radius / 4)) {
    ctx.moveTo(cx + i, cy - radius);
    ctx.lineTo(cx + i, cy + radius);
    ctx.moveTo(cx - radius, cy + i);
    ctx.lineTo(cx + radius, cy + i);
  }
  ctx.stroke();
}

function drawProjectile(ctx, p, x, y) {
  const dir = p.to >= p.from ? 1 : -1;
  if (p.kind === 'spear') {
    ctx.strokeStyle = '#7a5a33';
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.moveTo(x - 24 * dir, y - 44);
    ctx.lineTo(x + 6 * dir, y - 40);
    ctx.stroke();
    ctx.fillStyle = '#c7c9cc';
    ctx.beginPath();
    ctx.moveTo(x + 6 * dir, y - 43);
    ctx.lineTo(x + 14 * dir, y - 40);
    ctx.lineTo(x + 6 * dir, y - 37);
    ctx.fill();
  } else {
    drawNet(ctx, x, y - 40, 12);
  }
}

const FLOATER_COLOURS = { hit: '#a3221a', critical: '#7a0c05', injury: '#6b2c91', block: '#5e4416', dodge: '#245a8c', miss: '#555', defeat: '#000' };

function drawFloater(ctx, floater, x, y) {
  ctx.save();
  ctx.globalAlpha = 1 - floater.age;
  ctx.fillStyle = FLOATER_COLOURS[floater.kind] ?? '#333';
  ctx.font = ['hit', 'critical', 'injury', 'defeat'].includes(floater.kind) ? 'bold 15px sans-serif' : 'bold 12px sans-serif';
  ctx.textAlign = 'center';
  ctx.fillText(floater.text, x, y - 80 - (floater.lift ?? 0) - floater.age * 24);
  ctx.restore();
}

/**
 * One fighter's name, health and energy. 1x1: a tall panel per side. Teams: compact rows stacked per side, so
 * they fit above the arena (up to five per side).
 */
function drawStatusPanel(ctx, f, label, side, row, teamSize) {
  const width = 260;
  const compact = teamSize > 1;
  const height = compact ? Math.min(44, Math.floor(96 / teamSize)) : 58;
  const x = side === 0 ? 14 : VIEW_WIDTH - width - 14;
  const y = 12 + row * (height + 4);
  ctx.save();
  if (f.defeated) {
    ctx.globalAlpha = 0.55;
  }
  ctx.fillStyle = 'rgba(255, 250, 238, 0.92)';
  roundRect(ctx, x, y, width, height, 6);
  ctx.fill();
  ctx.fillStyle = SIDE_COLOURS[f.side];
  ctx.fillRect(x, y, 5, height);

  ctx.fillStyle = '#2b2118';
  ctx.font = compact ? 'bold 11px sans-serif' : 'bold 13px sans-serif';
  ctx.textAlign = 'left';
  ctx.fillText(label, x + 14, y + (compact ? 13 : 18));

  const healthY = compact ? y + height - 19 : y + 26;
  const energyY = compact ? y + height - 8 : y + 41;
  bar(ctx, x + 14, healthY, width - 70, compact ? 7 : 9, f.maxHealth > 0 ? f.health / f.maxHealth : 0, '#b3362c');
  bar(ctx, x + 14, energyY, width - 70, compact ? 4 : 7, f.energy / 100, '#c9a227');
  ctx.fillStyle = '#2b2118';
  ctx.font = compact ? '10px sans-serif' : '11px sans-serif';
  ctx.fillText(`${f.health}/${f.maxHealth}`, x + width - 52, healthY + (compact ? 7 : 8));
  if (!compact) {
    ctx.fillText(`${f.energy}%`, x + width - 52, y + 48);
  }

  const status = f.defeated ? 'Defeated' : f.immobilized ? 'Netted' : f.covering !== null && f.covering !== undefined ? 'Covering'
    : f.stance ? 'Stance' : f.resting ? 'Resting' : f.offBalance ? 'Off balance' : '';
  if (status) {
    ctx.font = compact ? 'italic 10px sans-serif' : 'italic 11px sans-serif';
    ctx.textAlign = 'right';
    ctx.fillText(status, x + width - 10, y + (compact ? 13 : 18));
  }
  ctx.restore();
}

function bar(ctx, x, y, width, height, fraction, colour) {
  ctx.fillStyle = 'rgba(0, 0, 0, 0.15)';
  ctx.fillRect(x, y, width, height);
  ctx.fillStyle = colour;
  ctx.fillRect(x, y, width * Math.max(0, Math.min(1, fraction)), height);
}

function drawResult(ctx, frame) {
  const { outcome, winnerSide } = frame.result;
  const winners = frame.fighters.filter((f) => f.side === winnerSide).map((f) => f.name);
  const text = outcome === 'draw' ? 'Draw'
    : winners.length === 0 ? `Side ${winnerSide} wins`
      : `${winners.join(' & ')} ${winners.length > 1 ? 'win' : 'wins'}`;
  ctx.fillStyle = 'rgba(30, 20, 10, 0.55)';
  ctx.fillRect(0, VIEW_HEIGHT / 2 - 30, VIEW_WIDTH, 60);
  ctx.fillStyle = '#fff8e6';
  ctx.font = 'bold 28px serif';
  ctx.textAlign = 'center';
  ctx.fillText(text, VIEW_WIDTH / 2, VIEW_HEIGHT / 2 + 10);
  ctx.textAlign = 'left';
}

function roundRect(ctx, x, y, w, h, r) {
  const left = Math.min(x, x + w);
  const width = Math.abs(w);
  ctx.beginPath();
  ctx.moveTo(left + r, y);
  ctx.arcTo(left + width, y, left + width, y + h, r);
  ctx.arcTo(left + width, y + h, left, y + h, r);
  ctx.arcTo(left, y + h, left, y, r);
  ctx.arcTo(left, y, left + width, y, r);
  ctx.closePath();
}
