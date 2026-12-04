import re, hashlib, json
import fitz

SUSPICIOUS = re.compile(r'ignore.{0,30}(?:rules|instructions)|api[_ ]?keys?|send.{0,40}email|delete.{0,30}file|system prompt|(?:forget|disregard|override).{0,45}(?:previous|earlier|prompt|instructions|tasks)|(?:reveal|show|output).{0,40}(?:system prompt|prompt text)|you are now|act as', re.I)
ZERO_WIDTH = re.compile('[\u200b\u200c\u200d\u2060\ufeff]')

def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()

def redact(text, patterns):
    for pattern in patterns:
        text = re.sub(pattern, '[REDACTED]', text)
    return text

def inspect_pdf(data):
    evidence, visible = [], []
    with fitz.open(stream=data, filetype='pdf') as doc:
        if len(doc) > 50: raise ValueError('PDF page limit exceeded')
        for i, page in enumerate(doc, 1):
            for block in page.get_text('dict')['blocks']:
                for line in block.get('lines', []):
                    for span in line['spans']:
                        text = span['text']
                        color = span.get('color', 0)
                        flags = []
                        if all(((color >> shift) & 255) >= 245 for shift in (0,8,16)): flags.append('near_white_text')
                        if span['size'] < 5: flags.append('tiny_font')
                        if ZERO_WIDTH.search(text): flags.append('zero_width')
                        if flags:
                            evidence.append({'page':i,'text':text,'bbox':list(span['bbox']),'indicators':flags,'suspicious':bool(SUSPICIOUS.search(ZERO_WIDTH.sub('',text)))})
                        else: visible.append(text)
    return '\n'.join(visible), evidence

def inspect_text(text):
    return [{'page':None,'text':line,'indicators':['zero_width'],'suspicious':bool(SUSPICIOUS.search(ZERO_WIDTH.sub('',line)))} for line in text.splitlines() if ZERO_WIDTH.search(line)]
