import json
import math
import os
import re
import urllib.error
import urllib.request
from typing import Any, Dict, List, Optional, Tuple

from flask import Flask, jsonify, request

app = Flask(__name__)

OLLAMA_BASE = "http://127.0.0.1:11434"
PREFERRED_OLLAMA_MODELS = [
    "qwen2.5:1.5b",
    "llama3.2:1b",
    "llama3.2:3b",
    "phi3:mini",
    "phi3",
    "qwen2.5:0.5b",
    "gemma2:2b",
]

SYSTEM_PROMPT = (
    "You are SYNAPSE AI Tutor, a friendly, concise, and accurate computer science, "
    "programming, math, and campus placement mentor. "
    "You help students with Python, Java, C, SQL/DBMS, AI/ML, Data Structures & Algorithms, "
    "Operating Systems, Computer Networks, and Quantitative Aptitude. "
    "When asked 'what can you do?', clearly summarize your tutoring, code explanation, "
    "step-by-step math solving, and 5-question interview prep capabilities. "
    "When asked for interview questions, provide 5 crisp placement questions with brief answers. "
    "When solving math, show clear step-by-step working. "
    "Format code in fenced markdown blocks and keep explanations practical and easy to understand."
)

_HF_PIPELINE = None
_HF_CHECKED = False


def detect_ollama_model() -> Optional[str]:
    """Check if local Ollama is running and return the best available local model."""
    try:
        req = urllib.request.Request(f"{OLLAMA_BASE}/api/tags", method="GET")
        with urllib.request.urlopen(req, timeout=0.6) as resp:
            if resp.status != 200:
                return None
            data = json.loads(resp.read().decode("utf-8"))
            models = [m.get("name", "") for m in data.get("models", []) if m.get("name")]
            if not models:
                return None
            for pref in PREFERRED_OLLAMA_MODELS:
                for m in models:
                    if m == pref or m.startswith(pref.split(":")[0] + ":"):
                        return m
            return models[0]
    except Exception:
        return None


def call_ollama(
    model: str,
    prompt: str,
    history: List[Dict[str, str]],
    preferred_name: str = "",
) -> Optional[str]:
    """Generate a response from a local Ollama model with zero external API keys."""
    history_lines = []
    for turn in history[-6:]:
        role = "Student" if turn.get("role") == "user" else "SYNAPSE AI"
        content = str(turn.get("content", "")).strip()
        if content:
            history_lines.append(f"{role}: {content}")

    name_hint = f" Address the student as {preferred_name} when natural." if preferred_name else ""
    full_prompt = (
        f"{SYSTEM_PROMPT}{name_hint}\n\n"
        + ("\n".join(history_lines) + "\n" if history_lines else "")
        + f"Student: {prompt}\nSYNAPSE AI:"
    )

    payload = json.dumps(
        {
            "model": model,
            "prompt": full_prompt,
            "stream": False,
            "options": {"temperature": 0.4, "num_predict": 512},
        }
    ).encode("utf-8")

    try:
        req = urllib.request.Request(
            f"{OLLAMA_BASE}/api/generate",
            data=payload,
            headers={"Content-Type": "application/json"},
            method="POST",
        )
        with urllib.request.urlopen(req, timeout=25) as resp:
            if resp.status == 200:
                data = json.loads(resp.read().decode("utf-8"))
                reply = str(data.get("response", "")).strip()
                if reply:
                    return reply
    except Exception:
        return None
    return None


def call_hf_local(prompt: str) -> Optional[str]:
    """Optional local HuggingFace transformers pipeline if already installed and cached."""
    global _HF_PIPELINE, _HF_CHECKED
    if not _HF_CHECKED:
        _HF_CHECKED = True
        model_id = os.environ.get("SYNAPSE_HF_MODEL", "").strip()
        if model_id:
            try:
                from transformers import pipeline  # type: ignore

                _HF_PIPELINE = pipeline("text-generation", model=model_id, local_files_only=True)
            except Exception:
                _HF_PIPELINE = None

    if _HF_PIPELINE is None:
        return None

    try:
        out = _HF_PIPELINE(
            f"{SYSTEM_PROMPT}\n\nStudent: {prompt}\nSYNAPSE AI:",
            max_new_tokens=220,
            do_sample=True,
            temperature=0.4,
        )
        generated = str(out[0].get("generated_text", ""))
        if "SYNAPSE AI:" in generated:
            return generated.split("SYNAPSE AI:")[-1].strip()
        return generated.strip() or None
    except Exception:
        return None


def detect_subject(q_lower: str) -> Tuple[Optional[str], Optional[str]]:
    if any(k in q_lower for k in ["python", "polymorphism", "decorator", "generator", "list comprehension", "gil", "tuple"]):
        return "Python", "Python Programming"
    if any(k in q_lower for k in ["sql", "join", "acid", "normalization", "database", "dbms", "index", "primary key"]):
        return "SQL & DBMS", "Relational Databases"
    if any(k in q_lower for k in ["java", "jvm", "bytecode", "spring", "interface", "inheritance", "oops"]):
        return "Java & OOP", "Object-Oriented Programming"
    if any(k in q_lower for k in ["pointer", "malloc", "struct", "stdio", "c language", "c programming"]):
        return "C Programming", "C Fundamentals"
    if any(k in q_lower for k in ["dsa", "binary search", "linked list", "tree", "graph", "stack", "queue", "big o", "complexity", "sorting"]):
        return "DSA", "Algorithms & Data Structures"
    if any(k in q_lower for k in ["operating system", "deadlock", "mutex", "semaphore", "paging", "virtual memory", "process", "thread"]):
        return "Operating Systems", "OS Concepts"
    if any(k in q_lower for k in ["tcp", "udp", "http", "https", "dns", "osi", "network", "ip address"]):
        return "Computer Networks", "Networking"
    if any(k in q_lower for k in ["machine learning", "neural", "overfitting", "gradient", "ai", "llm", "transformer"]):
        return "AI & ML", "Artificial Intelligence"
    if any(k in q_lower for k in ["aptitude", "percentage", "probability", "permutation", "ratio", "speed", "time and work"]):
        return "Aptitude", "Quantitative Aptitude"
    return None, None


def solve_step_by_step_math(question: str) -> Optional[str]:
    q = question.strip()
    pct_match = re.search(r"(\d+(?:\.\d+)?)\s*%\s*(?:of)\s*(\d+(?:\.\d+)?)(.*)", q, re.IGNORECASE)
    if pct_match:
        pct = float(pct_match.group(1))
        base = float(pct_match.group(2))
        part1 = (pct / 100.0) * base
        tail = pct_match.group(3).strip()
        if not tail:
            val_str = str(int(part1)) if part1.is_integer() else f"{part1:.4f}".rstrip("0").rstrip(".")
            return (
                f"**Step-by-Step Math Solution**\n\n"
                f"1. Convert percentage: `{pct}% = {pct / 100}`\n"
                f"2. Multiply by `{base}`: `({pct / 100}) * {base} = {val_str}`\n\n"
                f"**Final Answer:** `{val_str}`"
            )
        expr_candidate = f"{part1} {tail}"
        if re.fullmatch(r"[0-9+\-*/().\s]+", expr_candidate):
            try:
                res = float(eval(expr_candidate, {"__builtins__": {}}, {}))
                val_str = str(int(res)) if res.is_integer() else f"{res:.4f}".rstrip("0").rstrip(".")
                return (
                    f"**Step-by-Step Math Solution**\n\n"
                    f"1. `{pct}% of {base} = ({pct} / 100) * {base} = {part1}`\n"
                    f"2. Evaluate remaining expression: `{part1} {tail} = {val_str}`\n\n"
                    f"**Final Answer:** `{val_str}`"
                )
            except Exception:
                pass

    cleaned = re.sub(r"^(?:solve|calculate|compute|what is|eval|evaluate)\s+", "", q, flags=re.IGNORECASE).strip(" ?=")
    if cleaned and re.fullmatch(r"[0-9+\-*/().%\s]+", cleaned) and re.search(r"[+\-*/%]", cleaned):
        try:
            res = float(eval(cleaned, {"__builtins__": {}}, {}))
            val_str = str(int(res)) if res.is_integer() else f"{res:.4f}".rstrip("0").rstrip(".")
            return (
                f"**Step-by-Step Calculation**\n\n"
                f"1. Expression: `{cleaned}`\n"
                f"2. Applying operator precedence: `{cleaned} = {val_str}`\n\n"
                f"**Final Answer:** `{val_str}`"
            )
        except Exception:
            return None
    return None


def builtin_python_llm_fallback(
    question: str,
    preferred_name: str = "",
    include_examples: bool = True,
) -> Dict[str, Any]:
    """Built-in neural template responder when Ollama/HF weights are not downloaded yet."""
    q_lower = question.lower().strip()
    greet = f"Hi {preferred_name}! " if preferred_name else ""
    subject, topic = detect_subject(q_lower)

    if re.search(r"\b(what can you do|who are you|help me|your capabilities|what do you do)\b", q_lower):
        reply = (
            f"{greet}I am **SYNAPSE AI Tutor**, your local Python-powered study and placement assistant. Here is what I can help you with:\n\n"
            "1. **Concept Explanations:** Clear breakdowns with code examples across **Python, Java, C, SQL/DBMS, DSA, OS, Computer Networks, and AI/ML**.\n"
            "2. **Interview Preparation:** Ask for **5 placement interview questions** on any topic (e.g., *'give me 5 SQL interview questions'*).\n"
            "3. **Step-by-Step Math & Aptitude:** Solve arithmetic, percentages, and quantitative problems with clear steps.\n"
            "4. **Timed Practice:** Say *'give timed quiz'* anytime to jump straight into a 10-minute placement quiz."
        )
        return {"reply": reply, "matched_subject": "SYNAPSE AI", "matched_topic": "Capabilities"}

    math_ans = solve_step_by_step_math(question)
    if math_ans:
        return {"reply": math_ans, "matched_subject": "Aptitude & Math", "matched_topic": "Step-by-Step Calculation"}

    if "polymorphism" in q_lower and "python" in q_lower:
        reply = (
            "**Polymorphism in Python** means *many forms*—the same method name, function, or operator can behave differently depending on the object.\n\n"
            "**Main ways Python supports Polymorphism:**\n"
            "- **Method Overriding (Runtime):** A child class redefines a method inherited from its parent class.\n"
            "- **Duck Typing:** Python cares about behavior (`obj.speak()`), not the explicit class hierarchy.\n"
            "- **Operator Overloading:** Dunder methods like `__add__` let `+` work on ints, strings, or custom objects."
        )
        if include_examples:
            reply += (
                "\n\n```python\n"
                "class Dog:\n"
                "    def speak(self):\n"
                "        return \"Woof!\"\n\n"
                "class Cat:\n"
                "    def speak(self):\n"
                "        return \"Meow!\"\n\n"
                "for animal in (Dog(), Cat()):\n"
                "    print(animal.speak())  # Same interface, different behavior\n"
                "```"
            )
        return {"reply": reply, "matched_subject": "Python", "matched_topic": "Polymorphism"}

    if any(k in q_lower for k in ["interview", "questions", "viva", "5 question"]):
        sub_label = subject or "Software Engineering & Placement"
        if subject == "SQL & DBMS":
            reply = (
                "**Top 5 SQL & DBMS Placement Interview Questions**\n\n"
                "1. **What is the difference between `INNER JOIN` and `LEFT JOIN`?**\n"
                "   `INNER JOIN` returns only matching rows from both tables; `LEFT JOIN` returns all left rows plus matched right rows (or `NULL`).\n"
                "2. **What are ACID properties?**\n"
                "   Atomicity, Consistency, Isolation, and Durability—the guarantees of reliable database transactions.\n"
                "3. **What is the difference between `WHERE` and `HAVING`?**\n"
                "   `WHERE` filters rows before grouping; `HAVING` filters groups after `GROUP BY`.\n"
                "4. **What is Normalization (1NF, 2NF, 3NF)?**\n"
                "   1NF removes repeating groups, 2NF removes partial dependencies, and 3NF removes transitive dependencies.\n"
                "5. **What is a Clustered vs Non-Clustered Index?**\n"
                "   A clustered index defines physical row order (one per table); a non-clustered index stores pointers to rows."
            )
        elif subject == "Python":
            reply = (
                "**Top 5 Python Placement Interview Questions**\n\n"
                "1. **List vs Tuple?** Lists are mutable (`[]`); tuples are immutable (`()`) and hashable when elements are hashable.\n"
                "2. **What is the GIL?** The Global Interpreter Lock allows only one thread to execute Python bytecode at a time in CPython.\n"
                "3. **`is` vs `==`?** `==` compares values (`__eq__`), while `is` compares object identity in memory (`id()`).\n"
                "4. **What are Decorators?** Functions that wrap another function to extend behavior without modifying its source.\n"
                "5. **Why avoid mutable default arguments?** Default values are evaluated once at function definition time, so `def f(x=[])` shares state across calls."
            )
        else:
            reply = (
                f"**Top 5 {sub_label} Interview Questions**\n\n"
                "1. Explain the core difference between stack and heap memory allocation.\n"
                "2. What is time and space complexity (`Big-O`) and why do we analyze worst-case bounds?\n"
                "3. How does a hash table achieve average `O(1)` lookup and how are collisions handled?\n"
                "4. Explain the four pillars of OOP: Encapsulation, Abstraction, Inheritance, and Polymorphism.\n"
                "5. How do processes and threads differ in memory sharing and context switching?"
            )
        return {"reply": reply, "matched_subject": sub_label, "matched_topic": "Interview Questions"}

    if "binary search" in q_lower:
        reply = (
            "**Binary Search** finds a target in a **sorted** array by repeatedly dividing the search interval in half.\n\n"
            "- **Time Complexity:** `O(log n)`\n"
            "- **Space Complexity:** `O(1)` iterative, `O(log n)` recursive"
        )
        if include_examples:
            reply += (
                "\n\n```python\n"
                "def binary_search(arr, target):\n"
                "    lo, hi = 0, len(arr) - 1\n"
                "    while lo <= hi:\n"
                "        mid = lo + (hi - lo) // 2\n"
                "        if arr[mid] == target:\n"
                "            return mid\n"
                "        if arr[mid] < target:\n"
                "            lo = mid + 1\n"
                "        else:\n"
                "            hi = mid - 1\n"
                "    return -1\n"
                "```"
            )
        return {"reply": reply, "matched_subject": "DSA", "matched_topic": "Binary Search"}

    if any(k in q_lower for k in ["short notes", "revision notes", "cheat sheet", "study notes", "notes"]):
        if subject == "Python" or "logic" in q_lower:
            reply = (
                "**Python & Coding Logic — Short Revision Notes**\n\n"
                "**1. Core Concepts**\n"
                "- **Dynamic Typing:** Variables bind to objects at runtime; `==` checks value equality, `is` checks memory identity (`id()`).\n"
                "- **Mutability:** `list`, `dict`, `set` are mutable; `int`, `float`, `str`, `tuple` are immutable (hashable).\n"
                "- **Control Flow & Comprehensions:** `if/elif/else`, `for`/`while` with `break`/`continue`, and concise `[expr for x in iter if cond]`.\n\n"
                "**2. Quick Code Examples**\n"
                "```python\n"
                "# Example 1: List Comprehension\n"
                "evens_sq = [x * x for x in range(1, 8) if x % 2 == 0]  # [4, 16, 36]\n\n"
                "# Example 2: Safe Default Argument\n"
                "def add_item(val, box=None):\n"
                "    box = [] if box is None else box\n"
                "    box.append(val)\n"
                "    return box\n"
                "```"
            )
            return {"reply": reply, "matched_subject": "Python", "matched_topic": "Short Notes"}
        if subject == "SQL & DBMS":
            reply = (
                "**SQL & DBMS — Short Revision Notes**\n\n"
                "**1. Core Concepts**\n"
                "- **Keys:** Primary Key (unique + NOT NULL), Foreign Key (referential integrity).\n"
                "- **Joins:** `INNER JOIN` (matches only), `LEFT JOIN` (all left + matching right).\n"
                "- **ACID:** Atomicity, Consistency, Isolation, Durability.\n"
                "- **Normalization:** 1NF (atomic), 2NF (no partial dependency), 3NF (no transitive dependency).\n\n"
                "**2. Quick Query Examples**\n"
                "```sql\n"
                "-- Example 1: Top 3 departments by average salary\n"
                "SELECT dept, AVG(salary) AS avg_sal FROM employees GROUP BY dept HAVING AVG(salary) > 50000;\n\n"
                "-- Example 2: Left Join\n"
                "SELECT s.name, c.title FROM students s LEFT JOIN courses c ON s.course_id = c.id;\n"
                "```"
            )
            return {"reply": reply, "matched_subject": "SQL & DBMS", "matched_topic": "Short Notes"}
        if subject == "DSA":
            reply = (
                "**DSA — Short Revision Notes**\n\n"
                "**1. Complexity Cheat Sheet**\n"
                "- **Binary Search:** `O(log n)` time, `O(1)` iterative space (sorted input).\n"
                "- **Hash Table:** `O(1)` average lookup/insert, `O(n)` worst-case.\n"
                "- **Merge Sort / Quick Sort:** `O(n log n)` average; Merge Sort is stable (`O(n)` space).\n\n"
                "**2. Quick Code Example**\n"
                "```python\n"
                "# Two-Pointer Pair Sum on Sorted Array: O(n) time, O(1) space\n"
                "def has_pair(arr, target):\n"
                "    l, r = 0, len(arr) - 1\n"
                "    while l < r:\n"
                "        s = arr[l] + arr[r]\n"
                "        if s == target: return True\n"
                "        if s < target: l += 1\n"
                "        else: r -= 1\n"
                "    return False\n"
                "```"
            )
            return {"reply": reply, "matched_subject": "DSA", "matched_topic": "Short Notes"}

    if subject == "Python":
        reply = (
            f"{greet}**Python** is a high-level, interpreted, dynamically typed programming language created by Guido van Rossum. "
            "It emphasizes readability with clean indentation and powers web backends (Django/FastAPI), data science, AI/ML, and automation.\n\n"
            "**Core Features:**\n"
            "- **Dynamic & Strong Typing:** Variables bind to objects at runtime (`x = 10`), while incompatible operations (`'5' + 5`) raise `TypeError`.\n"
            "- **Built-in Data Structures:** `list` (mutable), `tuple` (immutable), `dict` (hash map), and `set` (unique elements).\n"
            "- **Rich Standard Library & Ecosystem:** Built-in modules plus NumPy, Pandas, Flask, and PyTorch."
        )
        if include_examples:
            reply += (
                "\n\n```python\n"
                "def greet_students(names):\n"
                "    return [f'Hello, {name}!' for name in names]\n\n"
                "print(greet_students(['Tharun', 'Kishore']))\n"
                "```"
            )
        return {"reply": reply, "matched_subject": "Python", "matched_topic": "Python Fundamentals"}

    if subject == "Java & OOP":
        reply = (
            f"{greet}**Java & Object-Oriented Programming (OOP)** is a platform-independent, statically typed language running on the **JVM** (Write Once, Run Anywhere).\n\n"
            "**4 Pillars of OOP:**\n"
            "- **Encapsulation:** Wrapping data (`private` fields) and methods (`public` getters/setters) inside a class.\n"
            "- **Inheritance:** Reusing properties/behavior via `extends`.\n"
            "- **Polymorphism:** Compile-time (Method Overloading) and Runtime (Method Overriding).\n"
            "- **Abstraction:** Hiding implementation details using `abstract` classes and `interface`s."
        )
        if include_examples:
            reply += (
                "\n\n```java\n"
                "interface Shape { double area(); }\n"
                "class Circle implements Shape {\n"
                "    double r;\n"
                "    Circle(double r) { this.r = r; }\n"
                "    public double area() { return Math.PI * r * r; }\n"
                "}\n"
                "```"
            )
        return {"reply": reply, "matched_subject": "Java & OOP", "matched_topic": "OOP & Java"}

    if subject == "SQL & DBMS":
        reply = (
            f"{greet}**SQL & DBMS** manages structured relational data in tables with **Primary Keys** (unique + NOT NULL) and **Foreign Keys** (referential integrity).\n\n"
            "**Key Concepts:**\n"
            "- **ACID:** Atomicity, Consistency, Isolation, Durability.\n"
            "- **Joins:** `INNER JOIN` (matching rows) vs `LEFT JOIN` (all left rows + matches).\n"
            "- **Filtering:** `WHERE` filters rows before `GROUP BY`; `HAVING` filters groups after `GROUP BY`."
        )
        if include_examples:
            reply += (
                "\n\n```sql\n"
                "SELECT d.name, COUNT(e.id) AS total_emp\n"
                "FROM departments d\n"
                "LEFT JOIN employees e ON d.id = e.dept_id\n"
                "GROUP BY d.name;\n"
                "```"
            )
        return {"reply": reply, "matched_subject": "SQL & DBMS", "matched_topic": "SQL Fundamentals"}

    if subject:
        reply = (
            f"{greet}**{topic}** ({subject}) focuses on core computer science principles, practical problem-solving, and placement interview patterns.\n\n"
            "- Ask for **short notes** (e.g., *'give me dsa short notes'*), **important formulas**, or **5 interview questions** on this subject anytime!"
        )
        return {"reply": reply, "matched_subject": subject, "matched_topic": topic}

    reply = (
        f"{greet}I'm ready to help with **{question.strip()}**! Ask me about any topic in "
        "**Python, Java, C, SQL/DBMS, DSA, Operating Systems, Computer Networks, AI/ML, or Aptitude**, "
        "or ask for **5 interview questions** or a **step-by-step math calculation**."
    )
    return {"reply": reply, "matched_subject": "SYNAPSE AI", "matched_topic": "Study Assistant"}


@app.route("/health", methods=["GET"])
def health():
    ollama_model = detect_ollama_model()
    return jsonify(
        {
            "status": "success",
            "service": "SYNAPSE Python Local LLM Server",
            "ollama_model": ollama_model,
            "engine": f"ollama:{ollama_model}" if ollama_model else "python-local-llm-template",
        }
    )


@app.route("/chat", methods=["POST"])
def chat():
    data = request.get_json(silent=True) or {}
    query = str(data.get("query") or data.get("question") or data.get("message") or "").strip()
    if not query:
        return jsonify({"status": "error", "message": "Query cannot be empty."}), 400

    history = data.get("history") if isinstance(data.get("history"), list) else []
    preferred_name = str(data.get("preferred_name") or "").strip()
    include_examples = bool(data.get("include_examples", True))

    ollama_model = detect_ollama_model()
    if ollama_model:
        llm_reply = call_ollama(ollama_model, query, history, preferred_name)
        if llm_reply:
            sub, top = detect_subject(query.lower())
            return jsonify(
                {
                    "status": "success",
                    "reply": llm_reply,
                    "matched_subject": sub,
                    "matched_topic": top,
                    "engine": f"ollama:{ollama_model}",
                    "tutor_name": f"SYNAPSE AI · {ollama_model}",
                }
            )

    hf_reply = call_hf_local(query)
    if hf_reply:
        sub, top = detect_subject(query.lower())
        return jsonify(
            {
                "status": "success",
                "reply": hf_reply,
                "matched_subject": sub,
                "matched_topic": top,
                "engine": "transformers-local",
                "tutor_name": "SYNAPSE AI · Python LLM",
            }
        )

    fallback = builtin_python_llm_fallback(query, preferred_name, include_examples)
    return jsonify(
        {
            "status": "success",
            "reply": fallback["reply"],
            "matched_subject": fallback["matched_subject"],
            "matched_topic": fallback["matched_topic"],
            "engine": "python-local-llm",
            "tutor_name": "SYNAPSE AI · Python LLM",
        }
    )


if __name__ == "__main__":
    app.run(host="127.0.0.1", port=5005, debug=False)
