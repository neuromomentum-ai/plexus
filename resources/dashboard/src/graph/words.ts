/** The engine's sentence of a node no connection leads to from the trigger, and the page's. */
const UNREACHED = 'no edge reaches this node from the trigger'
const UNREACHED_HERE = 'no connection reaches this node from the trigger'

/** The engine's sentence of a port more than one connection leaves, after the port's name, and the page's. */
const DOUBLED = ': more than one edge leaves this port'
const DOUBLED_HERE = ': more than one connection leaves this port'

/** The engine's sentence that points at an item of the stored list of edges by its number. */
const STORED_ITEM = /^edge \d+: (from|port|to) must be a string$/

/** The engine's sentence that names a connection by its ends: "edge a.out -> b: no node b". */
const BY_ENDS = /^edge (?=.+ -> .+: )/

/**
 * A sentence of the engine in the page's words. The engine calls what joins two nodes an edge, and the page a
 * connection: its three sentences of a connection a person draws say "connection" here. The one that points at an item
 * of the stored list by its number ("edge 0: from must be a string") is left, since it names a place in the stored
 * graph, where the list is `edges`; so is every other sentence, one that merely holds the word among them.
 */
export function pageWords(sentence: string): string {
  if (sentence === UNREACHED || sentence.endsWith(`: ${UNREACHED}`)) {
    return sentence.slice(0, sentence.length - UNREACHED.length) + UNREACHED_HERE
  }

  if (sentence.endsWith(DOUBLED)) {
    return sentence.slice(0, sentence.length - DOUBLED.length) + DOUBLED_HERE
  }

  return STORED_ITEM.test(sentence) ? sentence : sentence.replace(BY_ENDS, 'connection ')
}

/** Each sentence of a list in the page's words, in its order. */
export function pageWordsOf(sentences: readonly string[]): string[] {
  return sentences.map(pageWords)
}
