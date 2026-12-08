import { VIEW_HEIGHT, VIEW_WIDTH, drawFrame } from './renderer.js';

/**
 * Plays a replay on a canvas with requestAnimationFrame.
 * Reports the whole tick (and play state) through onChange so the page can update its controls and feed.
 *
 * @param {object} options
 * @param {HTMLCanvasElement} options.canvas
 * @param {ReturnType<typeof import('./replay.js').createReplay>} options.replay
 * @param {{ arenaWidth: number, labels: string[] }} options.drawOptions
 * @param {(state: { tick: number, playing: boolean, speed: number }) => void} [options.onChange]
 * @param {object} [options.env] injectable timing functions (tests)
 */
export function createReplayPlayer({ canvas, replay, drawOptions, onChange = () => {}, env = {} }) {
  const requestFrame = env.requestFrame ?? ((cb) => window.requestAnimationFrame(cb));
  const cancelFrame = env.cancelFrame ?? ((id) => window.cancelAnimationFrame(id));
  const now = env.now ?? (() => performance.now());
  const pixelRatio = env.pixelRatio ?? (window.devicePixelRatio || 1);

  canvas.width = VIEW_WIDTH * pixelRatio;
  canvas.height = VIEW_HEIGHT * pixelRatio;
  const ctx = canvas.getContext('2d');
  ctx.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);

  let tick = 0;
  let playing = false;
  let speed = 1;
  let last = 0;
  let frameId = null;
  let reportedTick = -1;
  let destroyed = false;

  function report(force = false) {
    const whole = Math.floor(tick);
    if (force || whole !== reportedTick) {
      reportedTick = whole;
      onChange({ tick: whole, playing, speed });
    }
  }

  function draw() {
    drawFrame(ctx, replay.frameAt(tick), drawOptions);
  }

  function loop(time) {
    frameId = null;
    if (destroyed || !playing) {
      return;
    }
    tick += ((time - last) / replay.tickMs) * speed;
    last = time;
    if (tick >= replay.duration) {
      tick = replay.duration;
      playing = false;
      draw();
      report(true);
      return;
    }
    draw();
    report();
    frameId = requestFrame(loop);
  }

  const player = {
    play() {
      if (destroyed || playing) {
        return;
      }
      if (tick >= replay.duration) {
        tick = 0;
      }
      playing = true;
      last = now();
      report(true);
      frameId = requestFrame(loop);
    },
    pause() {
      playing = false;
      if (frameId !== null) {
        cancelFrame(frameId);
        frameId = null;
      }
      report(true);
    },
    toggle() {
      if (playing) {
        player.pause();
      } else {
        player.play();
      }
    },
    seek(target) {
      tick = Math.max(0, Math.min(replay.duration, Number(target) || 0));
      last = now();
      draw();
      report(true);
    },
    setSpeed(value) {
      speed = value > 0 ? value : 1;
      report(true);
    },
    destroy() {
      destroyed = true;
      playing = false;
      if (frameId !== null) {
        cancelFrame(frameId);
        frameId = null;
      }
    },
    get canvas() {
      return canvas;
    },
  };

  draw();
  report(true);
  return player;
}
