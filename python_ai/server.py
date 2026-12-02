import re
from contextlib import asynccontextmanager
from typing import List, Optional

import torch
from fastapi import FastAPI
from pydantic import BaseModel
from transformers import AutoModelForCausalLM, AutoTokenizer

MODEL_ID = "Qwen/Qwen2.5-0.5B-Instruct"

SYSTEM_PROMPT = (
    "You are SYNAPSE AI, a warm, intelligent study & placement companion. "
    "Give crisp explanations, single clean code examples when asked—strictly obeying "
    "negative constraints like 'no code'—step-by-step math verification, and a helpful "
    "follow-up question. Never use raw LaTeX delimiters like \\( or \\)."
)

tokenizer = None
model = None


class ChatTurn(BaseModel):
    role: str
    content: str


class ChatRequest(BaseModel):
    question: str
    history: Optional[List[ChatTurn]] = None
    preferred_name: Optional[str] = ""


def sanitize_reply(text: str) -> str:
    cleaned = text.replace("\\(", "").replace("\\)", "").replace("\\[", "").replace("\\]", "")
    replacements = {
        "\\times": "×",
        "\\div": "÷",
        "\\approx": "≈",
        "\\leq": "≤",
        "\\le": "≤",
        "\\geq": "≥",
        "\\ge": "≥",
        "\\neq": "≠",
        "\\ne": "≠",
    }
    for k, v in replacements.items():
        cleaned = cleaned.replace(k, v)
    cleaned = re.sub(r"\\sqrt\{([^}]+)\}", r"√(\1)", cleaned)
    return cleaned.strip()


@asynccontextmanager
async def lifespan(app: FastAPI):
    global tokenizer, model
    print(f"Loading {MODEL_ID}...")
    tokenizer = AutoTokenizer.from_pretrained(MODEL_ID)
    model = AutoModelForCausalLM.from_pretrained(
        MODEL_ID,
        torch_dtype="auto",
        device_map="auto",
    )
    model.eval()
    print(f"{MODEL_ID} loaded and ready.")
    yield


app = FastAPI(title="SYNAPSE Local AI Server", lifespan=lifespan)


@app.get("/health")
def health():
    return {"status": "ok", "model": MODEL_ID, "loaded": model is not None}


@app.post("/chat")
def chat(req: ChatRequest):
    system_text = SYSTEM_PROMPT
    if req.preferred_name and req.preferred_name.strip():
        system_text += f" The student's name is {req.preferred_name.strip()}."

    messages = [{"role": "system", "content": system_text}]
    if req.history:
        for turn in req.history[-6:]:
            role = "assistant" if turn.role == "assistant" else "user"
            content = (turn.content or "").strip()
            if content:
                messages.append({"role": role, "content": content})

    messages.append({"role": "user", "content": req.question.strip()})

    prompt_text = tokenizer.apply_chat_template(
        messages,
        tokenize=False,
        add_generation_prompt=True,
    )
    inputs = tokenizer([prompt_text], return_tensors="pt").to(model.device)

    with torch.no_grad():
        generated_ids = model.generate(
            **inputs,
            max_new_tokens=320,
            do_sample=True,
            temperature=0.6,
            top_p=0.9,
            pad_token_id=tokenizer.eos_token_id,
        )

    output_ids = generated_ids[0][inputs.input_ids.shape[1]:]
    raw_reply = tokenizer.decode(output_ids, skip_special_tokens=True)
    reply = sanitize_reply(raw_reply)
    return {"status": "success", "reply": reply}
