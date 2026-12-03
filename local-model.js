const MODEL_URL = 'assets/models/insectdct/insectdct-cls-v7-eff2s_224_fp16.tflite';
const LABELS_URL = 'assets/models/insectdct/insectdct-cls-v7-eff2s_224_fp16.json';
const DETECTOR_URL = 'assets/models/insectdct/insectdct-v8s_640_fp16.tflite';
const BIOCLIP_MODEL_URL = 'assets/models/bioclip-2/bioclip-2_224_fp16.tflite';
const BIOCLIP_MANIFEST_URL = 'assets/models/bioclip-2/bioclip-2_224_fp16.json';
const BIOCLIP_PACK_URL = 'assets/models/bioclip-2/bioclip-2_pollinator-orders-asia_v1.fpack';
const LITERT_MODULE_URL = 'https://esm.sh/@litertjs/core@2.6.0?bundle';
const LITERT_WASM_URL = 'https://cdn.jsdelivr.net/npm/@litertjs/core@2.6.0/wasm/';
const DETECTOR_SIZE = 640;
const IMAGE_SIZE = 224;
const BIOCLIP_DIMENSION = 768;
const BIOCLIP_LOGIT_SCALE = 100;
const MIN_DETECTION_SCORE = 0.25;
const DETECTION_CROP_MARGIN = 0.2;
let classifierPromise = null;
let detectorPromise = null;
let bioClipPromise = null;
let liteRtPromise = null;
let halfFloatValues = null;
let bioClipInferenceFailed = false;

async function loadLiteRt() {
  if (!liteRtPromise) {
    liteRtPromise = (async () => {
      const liteRt = await import(LITERT_MODULE_URL);
      await liteRt.loadLiteRt(LITERT_WASM_URL);
      return liteRt;
    })().catch(error => {
      liteRtPromise = null;
      throw error;
    });
  }
  return liteRtPromise;
}

async function loadDetector() {
  if (!detectorPromise) {
    detectorPromise = (async () => {
      const liteRt = await loadLiteRt();
      const model = await liteRt.loadAndCompile(DETECTOR_URL, { accelerator: 'wasm' });
      return { liteRt, model };
    })().catch(error => {
      detectorPromise = null;
      throw error;
    });
  }
  return detectorPromise;
}

async function loadClassifier() {
  if (!classifierPromise) {
    classifierPromise = (async () => {
      const [liteRt, labelsResponse] = await Promise.all([
        loadLiteRt(),
        fetch(LABELS_URL)
      ]);
      if (!labelsResponse.ok) {
        throw new Error('Daftar kategori model lokal tidak dapat dimuat.');
      }

      const labels = await labelsResponse.json();
      const heads = labels.heads;
      if (!Array.isArray(heads)
        || heads.length !== 3
        || !heads[0]
        || !heads[1]
        || !heads[2]
        || !Array.isArray(heads[0].classes)
        || !Array.isArray(heads[1].classes)
        || !Array.isArray(heads[2].classes)
        || heads[0].classes.length !== 19
        || heads[1].classes.length !== 41
        || heads[2].classes.length !== 104) {
        throw new Error('Daftar kategori model lokal tidak valid.');
      }

      const model = await liteRt.loadAndCompile(MODEL_URL, { accelerator: 'wasm' });
      return { liteRt, model, heads: heads.map(head => head.classes) };
    })().catch(error => {
      classifierPromise = null;
      console.error('Local insect classifier failed to load:', error);
      const detail = error instanceof Error ? error.message : String(error);
      throw new Error(`Model lokal gagal dimuat. Pastikan internet aktif untuk memuat runtime LiteRT.js. ${detail}`);
    });
  }
  return classifierPromise;
}

function parseLabelPack(buffer) {
  if (buffer.byteLength < 8) {
    throw new Error('Label pack BioCLIP terlalu pendek.');
  }

  const bytes = new Uint8Array(buffer, 0, 4);
  if (String.fromCharCode(bytes[0], bytes[1], bytes[2], bytes[3]) !== 'FPK1') {
    throw new Error('Format label pack BioCLIP tidak dikenali.');
  }

  const view = new DataView(buffer);
  const headerLength = view.getUint32(4, true);
  const payloadOffset = 8 + headerLength;
  if (payloadOffset > buffer.byteLength) {
    throw new Error('Header label pack BioCLIP tidak lengkap.');
  }

  const header = JSON.parse(new TextDecoder().decode(new Uint8Array(buffer, 8, headerLength)));
  const rows = Number(header.rows);
  const dimension = Number(header.dim);
  const expectedPayloadBytes = rows * dimension * 2;
  if (header.format !== 'fpack'
    || header.dtype !== 'f16'
    || !Number.isInteger(rows)
    || rows <= 0
    || dimension !== BIOCLIP_DIMENSION
    || !Array.isArray(header.ranks)
    || header.ranks.length !== 7
    || !Array.isArray(header.labels)
    || header.labels.length !== rows
    || buffer.byteLength - payloadOffset !== expectedPayloadBytes) {
    throw new Error('Ukuran atau isi label pack BioCLIP tidak sesuai dengan model.');
  }

  return {
    header,
    rows,
    dimension,
    vectors: new DataView(buffer, payloadOffset, expectedPayloadBytes)
  };
}

async function loadBioClip() {
  if (!bioClipPromise) {
    bioClipPromise = (async () => {
      const [liteRt, manifestResponse, packResponse] = await Promise.all([
        loadLiteRt(),
        fetch(BIOCLIP_MANIFEST_URL),
        fetch(BIOCLIP_PACK_URL)
      ]);
      if (!manifestResponse.ok || !packResponse.ok) {
        throw new Error('Manifest atau label pack BioCLIP tidak dapat dimuat dari XAMPP.');
      }

      const [manifest, packBuffer] = await Promise.all([
        manifestResponse.json(),
        packResponse.arrayBuffer()
      ]);
      if (manifest.dim !== BIOCLIP_DIMENSION || manifest.input_size !== IMAGE_SIZE) {
        throw new Error('Manifest model BioCLIP tidak sesuai dengan ukuran yang didukung.');
      }

      const pack = parseLabelPack(packBuffer);
      if (manifest.kind !== 'embedder' || pack.header.model_id !== manifest.model_id) {
        throw new Error('Model BioCLIP dan label pack tidak cocok.');
      }

      const model = await liteRt.loadAndCompile(BIOCLIP_MODEL_URL, { accelerator: 'wasm' });
      return { liteRt, model, manifest, pack };
    })().catch(error => {
      bioClipPromise = null;
      throw error;
    });
  }
  return bioClipPromise;
}

function prepareImage(image, size, background, crop) {
  const canvas = document.createElement('canvas');
  canvas.width = size;
  canvas.height = size;
  const context = canvas.getContext('2d', { willReadFrequently: true });
  if (!context) {
    throw new Error('Browser tidak dapat menyiapkan foto untuk model lokal.');
  }

  const source = crop || { left: 0, top: 0, width: image.width, height: image.height };
  const scale = size / Math.max(source.width, source.height);
  const drawWidth = Math.round(source.width * scale);
  const drawHeight = Math.round(source.height * scale);
  const offsetX = Math.floor((size - drawWidth) / 2);
  const offsetY = Math.floor((size - drawHeight) / 2);
  context.fillStyle = background;
  context.fillRect(0, 0, size, size);
  context.drawImage(
    image,
    source.left,
    source.top,
    source.width,
    source.height,
    offsetX,
    offsetY,
    drawWidth,
    drawHeight
  );

  const pixels = context.getImageData(0, 0, size, size).data;
  const planeSize = size * size;
  const inputData = new Float32Array(planeSize * 3);
  for (let pixel = 0; pixel < planeSize; pixel += 1) {
    const source = pixel * 4;
    inputData[pixel] = pixels[source] / 255;
    inputData[planeSize + pixel] = pixels[source + 1] / 255;
    inputData[planeSize * 2 + pixel] = pixels[source + 2] / 255;
  }

  return inputData;
}

async function detectInsect(image, detector, liteRt) {
  const inputData = prepareImage(image, DETECTOR_SIZE, '#727272');
  const input = new liteRt.Tensor(inputData, [1, 3, DETECTOR_SIZE, DETECTOR_SIZE]);
  let outputs = [];
  try {
    outputs = await detector.run(input);
    if (!Array.isArray(outputs) || outputs.length !== 1) {
      throw new Error('Detektor serangga mengembalikan format hasil yang tidak didukung.');
    }

    const scores = await outputs[0].data();
    const boxCount = 8400;
    if (scores.length !== boxCount * 5) {
      throw new Error('Ukuran hasil detektor serangga tidak sesuai.');
    }

    let bestIndex = -1;
    let bestScore = 0;
    for (let index = 0; index < boxCount; index += 1) {
      const score = scores[boxCount * 4 + index];
      if (!Number.isFinite(score)) {
        throw new Error('Detektor serangga menghasilkan skor yang tidak valid.');
      }
      if (score > bestScore) {
        bestScore = score;
        bestIndex = index;
      }
    }

    if (bestIndex < 0 || bestScore < MIN_DETECTION_SCORE) {
      return null;
    }

    const centerX = scores[bestIndex] * DETECTOR_SIZE;
    const centerY = scores[boxCount + bestIndex] * DETECTOR_SIZE;
    const boxWidth = scores[boxCount * 2 + bestIndex] * DETECTOR_SIZE;
    const boxHeight = scores[boxCount * 3 + bestIndex] * DETECTOR_SIZE;
    if (![centerX, centerY, boxWidth, boxHeight].every(Number.isFinite)
      || boxWidth <= 0
      || boxHeight <= 0) {
      throw new Error('Detektor serangga menghasilkan kotak yang tidak valid.');
    }

    const scale = DETECTOR_SIZE / Math.max(image.width, image.height);
    const resizedWidth = Math.round(image.width * scale);
    const resizedHeight = Math.round(image.height * scale);
    const offsetX = Math.floor((DETECTOR_SIZE - resizedWidth) / 2);
    const offsetY = Math.floor((DETECTOR_SIZE - resizedHeight) / 2);
    const marginX = boxWidth / scale * DETECTION_CROP_MARGIN;
    const marginY = boxHeight / scale * DETECTION_CROP_MARGIN;
    const left = Math.max(0, Math.floor((centerX - boxWidth / 2 - offsetX) / scale - marginX));
    const top = Math.max(0, Math.floor((centerY - boxHeight / 2 - offsetY) / scale - marginY));
    const right = Math.min(image.width, Math.ceil((centerX + boxWidth / 2 - offsetX) / scale + marginX));
    const bottom = Math.min(image.height, Math.ceil((centerY + boxHeight / 2 - offsetY) / scale + marginY));

    if (right <= left || bottom <= top) {
      return null;
    }
    return { left, top, width: right - left, height: bottom - top, score: bestScore };
  } finally {
    input.delete();
    outputs.forEach(output => output.delete());
  }
}

function getHalfFloatValues() {
  if (!halfFloatValues) {
    halfFloatValues = new Float32Array(65536);
    for (let bits = 0; bits < halfFloatValues.length; bits += 1) {
      const sign = bits & 0x8000 ? -1 : 1;
      const exponent = (bits >> 10) & 0x1f;
      const fraction = bits & 0x03ff;
      if (exponent === 0) {
        halfFloatValues[bits] = sign * fraction * (2 ** -24);
      } else if (exponent === 0x1f) {
        halfFloatValues[bits] = fraction === 0 ? sign * Infinity : Number.NaN;
      } else {
        halfFloatValues[bits] = sign * (1 + fraction / 1024) * (2 ** (exponent - 15));
      }
    }
  }
  return halfFloatValues;
}

function getBioClipCandidate(pack, row, score) {
  const entry = pack.header.labels[row];
  if (!Array.isArray(entry) || entry.length < 7) {
    throw new Error('Label pada pack BioCLIP tidak lengkap.');
  }

  const ranks = entry.slice(0, 7).map(value => value == null ? '' : String(value));
  const isSink = ranks[0] === 'none';
  let rankIndex = -1;
  for (let index = ranks.length - 1; index >= 0; index -= 1) {
    if (ranks[index]) {
      rankIndex = index;
      break;
    }
  }

  const commonName = entry.length > 7 && entry[7] != null ? String(entry[7]) : '';
  let label = '';
  if (isSink) {
    label = ranks[6] || commonName || 'Kategori non-serangga';
  } else if (rankIndex === 6) {
    label = [ranks[5], ranks[6]].filter(Boolean).join(' ');
  } else if (rankIndex >= 0) {
    label = ranks[rankIndex];
  }

  return {
    classIndex: row,
    label,
    score,
    rank: isSink || rankIndex < 0 ? 'model_category' : (pack.header.ranks[rankIndex] || 'model_category'),
    commonName,
    commonNameLocale: '',
    order: ranks[3],
    family: ranks[4],
    taxonId: null,
    taxonUrl: '',
    isSink
  };
}

function scoreBioClipEmbedding(embedding, manifest, pack) {
  if (embedding.length !== pack.dimension) {
    throw new Error('Ukuran embedding BioCLIP tidak cocok dengan label pack.');
  }

  let normSquared = 0;
  for (let index = 0; index < embedding.length; index += 1) {
    const value = embedding[index];
    if (!Number.isFinite(value)) {
      throw new Error('Model BioCLIP menghasilkan embedding yang tidak valid.');
    }
    normSquared += value * value;
  }
  const norm = Math.sqrt(normSquared);
  if (!Number.isFinite(norm) || norm === 0) {
    throw new Error('Model BioCLIP menghasilkan embedding kosong.');
  }
  const normalizedEmbedding = new Float32Array(embedding.length);
  for (let index = 0; index < embedding.length; index += 1) {
    normalizedEmbedding[index] = embedding[index] / norm;
  }

  const logitScale = Number(pack.header.logit_scale || manifest.logit_scale || BIOCLIP_LOGIT_SCALE);
  const temperature = Number(pack.header.temperature || 1);
  if (!Number.isFinite(logitScale) || logitScale <= 0
    || !Number.isFinite(temperature) || temperature <= 0) {
    throw new Error('Pengaturan skor pada label pack BioCLIP tidak valid.');
  }

  const scale = logitScale / temperature;
  const float16 = getHalfFloatValues();
  const topRows = [];
  let maxLogit = Number.NEGATIVE_INFINITY;
  let sumExp = 0;

  for (let row = 0; row < pack.rows; row += 1) {
    let similarity = 0;
    const rowOffset = row * pack.dimension * 2;
    for (let column = 0; column < pack.dimension; column += 1) {
      const vectorValue = float16[pack.vectors.getUint16(rowOffset + column * 2, true)];
      similarity += normalizedEmbedding[column] * vectorValue;
    }
    const logit = similarity * scale;
    if (!Number.isFinite(logit)) {
      throw new Error('Perbandingan embedding BioCLIP menghasilkan skor yang tidak valid.');
    }

    if (logit > maxLogit) {
      sumExp = Number.isFinite(maxLogit) ? sumExp * Math.exp(maxLogit - logit) + 1 : 1;
      maxLogit = logit;
    } else {
      sumExp += Math.exp(logit - maxLogit);
    }

    const candidate = { row, logit };
    if (!topRows.length || logit > topRows[0].logit) {
      topRows.unshift(candidate);
    } else if (topRows.length < 2 || logit > topRows[1].logit) {
      topRows.splice(1, 0, candidate);
    } else if (topRows.length < 3 || logit > topRows[2].logit) {
      topRows.splice(2, 0, candidate);
    }
    if (topRows.length > 3) topRows.length = 3;
  }

  if (!Number.isFinite(sumExp) || sumExp <= 0 || !topRows.length) {
    throw new Error('Skor BioCLIP tidak dapat dihitung.');
  }

  return topRows.map(item => getBioClipCandidate(
    pack,
    item.row,
    Math.exp(item.logit - maxLogit) / sumExp
  ));
}

async function classifyWithBioClip(image, bioClip, crop) {
  const inputData = prepareImage(image, IMAGE_SIZE, '#000000', crop);
  const input = new bioClip.liteRt.Tensor(inputData, [1, 3, IMAGE_SIZE, IMAGE_SIZE]);
  let outputs = [];
  try {
    outputs = await bioClip.model.run(input);
    if (!Array.isArray(outputs) || outputs.length !== 1) {
      throw new Error('Model BioCLIP mengembalikan format hasil yang tidak didukung.');
    }

    const embedding = await outputs[0].data();
    const candidates = scoreBioClipEmbedding(embedding, bioClip.manifest, bioClip.pack);
    const bestPrediction = candidates[0];
    if (!bestPrediction || !Number.isFinite(bestPrediction.score) || bestPrediction.score <= 0) {
      throw new Error('Model BioCLIP tidak menghasilkan kandidat yang valid.');
    }

    return {
      classIndex: bestPrediction.classIndex,
      label: bestPrediction.label,
      score: bestPrediction.score,
      candidates,
      modelName: 'BioCLIP 2 · daftar spesies Asia',
      modelId: 'bioclip-2'
    };
  } finally {
    input.delete();
    outputs.forEach(output => output.delete());
  }
}

async function classifyWithLegacyModel(image, classifier, crop) {
  const inputData = prepareImage(image, IMAGE_SIZE, '#000000', crop);
  const input = new classifier.liteRt.Tensor(inputData, [1, 3, IMAGE_SIZE, IMAGE_SIZE]);
  let outputs = [];
  try {
    outputs = await classifier.model.run(input);
    if (!Array.isArray(outputs) || outputs.length !== 1) {
      throw new Error('Model lokal mengembalikan format hasil yang tidak didukung.');
    }

    const scores = await outputs[0].data();
    const offsets = [0, classifier.heads[0].length, classifier.heads[0].length + classifier.heads[1].length];
    if (scores.length !== offsets[2] + classifier.heads[2].length) {
      throw new Error('Ukuran hasil model lokal tidak sesuai dengan daftar kategori.');
    }

    const getTopPredictions = (headIndex, limit) => {
      const classes = classifier.heads[headIndex];
      const offset = offsets[headIndex];
      let maxScore = Number.NEGATIVE_INFINITY;
      const logits = classes.map((label, index) => {
        const score = scores[offset + index];
        if (!Number.isFinite(score)) {
          throw new Error('Model lokal menghasilkan skor yang tidak valid. Coba foto lain.');
        }
        maxScore = Math.max(maxScore, score);
        return { classIndex: index, label, score };
      });

      const total = logits.reduce((sum, item) => sum + Math.exp(item.score - maxScore), 0);
      return logits
        .map(item => ({
          ...item,
          score: Math.exp(item.score - maxScore) / total
        }))
        .sort((left, right) => right.score - left.score)
        .slice(0, limit);
    };

    const candidates = getTopPredictions(2, 3);
    const bestPrediction = candidates[0];
    if (!bestPrediction || !Number.isFinite(bestPrediction.score) || bestPrediction.score <= 0) {
      throw new Error('Skor model lokal tidak dapat dihitung. Coba foto lain.');
    }

    return {
      classIndex: bestPrediction.classIndex,
      label: bestPrediction.label,
      score: bestPrediction.score,
      candidates,
      modelName: 'insectDCT V7 · 104 kategori',
      modelId: 'insectdct-v7'
    };
  } finally {
    input.delete();
    outputs.forEach(output => output.delete());
  }
}

async function classifyPhoto(file) {
  if (!file || !file.type.startsWith('image/')) {
    throw new Error('Pilih foto serangga yang valid terlebih dahulu.');
  }
  if (!window.createImageBitmap) {
    throw new Error('Browser ini tidak mendukung pemrosesan foto untuk model lokal.');
  }

  const image = await createImageBitmap(file);
  try {
    let detectedCrop = null;
    let detectionWarning = '';
    try {
      const { liteRt, model: detector } = await loadDetector();
      detectedCrop = await detectInsect(image, detector, liteRt);
      if (!detectedCrop) {
        detectionWarning = 'Serangga tidak terdeteksi dengan yakin. Hasil memakai seluruh foto; coba ambil foto lebih dekat dan fokus.';
      }
    } catch (error) {
      console.error('Local insect detector failed:', error);
      detectionWarning = 'Detektor tidak tersedia. Hasil memakai seluruh foto dan mungkin kurang akurat.';
    }

    let bioClip = null;
    let modelWarning = '';
    if (!bioClipInferenceFailed) {
      try {
        bioClip = await loadBioClip();
      } catch (error) {
        console.error('BioCLIP model could not be loaded; using the smaller local classifier:', error);
        modelWarning = 'BioCLIP tidak dapat dimuat; hasil memakai model insectDCT V7 dengan 104 kategori.';
      }
    } else {
      modelWarning = 'BioCLIP sebelumnya gagal dijalankan pada browser ini; hasil memakai model insectDCT V7 dengan 104 kategori.';
    }

    if (bioClip) {
      try {
        return {
          ...await classifyWithBioClip(image, bioClip, detectedCrop),
          detectionWarning
        };
      } catch (error) {
        console.error('BioCLIP inference failed; using the smaller local classifier:', error);
        bioClipInferenceFailed = true;
        bioClipPromise = null;
        modelWarning = 'BioCLIP gagal memproses foto pada browser ini; hasil memakai model insectDCT V7 dengan 104 kategori.';
      }
    }

    const classifier = await loadClassifier();
    return {
      ...await classifyWithLegacyModel(image, classifier, detectedCrop),
      detectionWarning,
      modelWarning
    };
  } finally {
    image.close();
  }
}

window.InsectModel = { classifyPhoto };
