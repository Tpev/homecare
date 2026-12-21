# Play for Memories annual artwork

The 35 new postcard scenes and 50 illustrated objects were generated with the built-in image generation tool. The [game art directory](../../../public/memories/art/) contains the individual WebP files. No third-party game artwork was used.

The four 3 × 3 sheets were separated in reading order. The lower right farm scene on sheet three was left out to keep the themes varied. The original lighthouse is `postcard.webp` and the new scenes run from `postcard-2.webp` through `postcard-36.webp`. Each has six descriptions in [postcards.php](../../../resources/memories/postcards.php) in reading order. The two transparent 5 × 5 object sheets were split, trimmed and saved individually. An object's lowercase name with spaces replaced by hyphens is its filename.

## Generation prompts

### Postcards 1

```text
Use case: illustration-story. A SQUARE GAME ART SPRITE SHEET consisting of EXACTLY NINE FULL-BLEED SQUARE PAINTINGS arranged in a precise regular 3 BY 3 grid (three columns, three rows, each tile 1/3 canvas width and height), equal sized tiles touch edge to edge, no gaps or dividing lines, no borders or captions, use whole canvas. Each cell is a DIFFERENT collectible travel postcard illustration for a jigsaw game. Each painting must have a big recognizable center of interest and specific interesting landmarks in EACH of its six sections (top and bottom x left middle right), avoid empty sky or uniformly colored areas. Charming vintage gouache with bright natural colors, fine paper texture, rich illustrative detail, crisp silhouettes, joyful light, like midcentury vacation prints. Appeal to adults. Vary palette. No text anywhere, absolutely NO letters, numerals, watermarks or frames. Strict order, read left to right:
ROW ONE: a red barn with a white silo and pumpkins in autumn | a red and yellow hot-air balloon over green patchwork fields | a Japanese wooden footbridge curved over koi pond with spring cherry blossoms.
ROW TWO: snowy mountain cabin with a glowing window and pine trees | orange striped tabby cat on a windowsill with pots of herbs | a little blue fishing boat with striped sail at a colorful hillside village port.
ROW THREE: green steam locomotive crossing a stone viaduct | two pink flamingos in turquoise tropical lagoon with palms | red striped awning and bicycles at a little outdoor Paris cafe.
```

### Postcards 2

```text
Use case: illustration-story. A SQUARE GAME ART SPRITE SHEET consisting of EXACTLY NINE FULL-BLEED SQUARE PAINTINGS arranged in a precise regular 3 BY 3 grid (three columns, three rows, each tile 1/3 canvas width and height), equal sized tiles touch edge to edge, no gaps or dividing lines, no borders or captions, use whole canvas. Each cell is a DIFFERENT collectible travel postcard illustration for a jigsaw game. Each painting must have a big recognizable center of interest and specific interesting landmarks in EACH of its six sections (top and bottom x left middle right), avoid empty sky or uniformly colored areas. Charming vintage gouache with bright natural colors, fine paper texture, rich illustrative detail, crisp silhouettes, joyful light, like midcentury vacation prints. Appeal to adults. Vary palette. No text anywhere, absolutely NO letters, numerals, watermarks or frames. Strict order, read left to right:
ROW ONE: red Dutch windmill and field of colorful tulips with a canal | sea turtle among colorful coral with bright fish | a vintage yellow tram climbing a steep hilly city street.
ROW TWO: an iron teapot and delicate cups on a patterned table by a sunny cottage window | a small wooden rowboat moored among lily pads below willow trees | deep red sandstone arch in a sunny desert with cactus and purple mountains.
ROW THREE: snowy owl perched high on a snow-laden branch with red berries at dusk | a picturesque neighborhood farmer's market stall overflowing with fruit | a bright red canoe at the edge of a mountain lake with autumn forest.
```

### Postcards 3

```text
Use case: illustration-story. A SQUARE GAME ART SPRITE SHEET consisting of EXACTLY NINE FULL-BLEED SQUARE PAINTINGS arranged in a precise regular 3 BY 3 grid (three columns, three rows, each tile 1/3 canvas width and height), equal sized tiles touch edge to edge, no gaps or dividing lines, no borders or captions, use whole canvas. Each cell is a DIFFERENT collectible travel postcard illustration for a jigsaw game. Each painting must have a big recognizable center of interest and specific interesting landmarks in EACH of its six sections (top and bottom x left middle right), avoid empty sky or uniformly colored areas. Charming vintage gouache with bright natural colors, fine paper texture, rich illustrative detail, crisp silhouettes, joyful light, like midcentury vacation prints. Appeal to adults. Vary palette. No text anywhere, absolutely NO letters, numerals, watermarks or frames. Strict order, read left to right:
ROW ONE: purple lavender fields and stone cottage with cypress trees | a tall old clock tower above a brick European town square with flowers | a curious red fox among woodland ferns and mushrooms in dappled sun.
ROW TWO: brightly painted carousel horse with carnival lights and striped tent roof | red suspension bridge across blue bay with sailboats | a rustic Italian pizza oven baking a pizza with fresh tomatoes and flour nearby.
ROW THREE: a coastal puffin perching on a grassy cliff above ocean waves | a golden saxophone leaning against a piano below a warmly glowing lamp | a vintage green pickup truck loaded with pumpkins beside a farm gate.
```

### Postcards 4

```text
Use case: illustration-story. A SQUARE GAME ART SPRITE SHEET consisting of EXACTLY NINE FULL-BLEED SQUARE PAINTINGS arranged in a precise regular 3 BY 3 grid (three columns, three rows, each tile 1/3 canvas width and height), equal sized tiles touch edge to edge, no gaps or dividing lines, no borders or captions, use whole canvas. Each cell is a DIFFERENT collectible travel postcard illustration for a jigsaw game. Each painting must have a big recognizable center of interest and specific interesting landmarks in EACH of its six sections (top and bottom x left middle right), avoid empty sky or uniformly colored areas. Charming vintage gouache with bright natural colors, fine paper texture, rich illustrative detail, crisp silhouettes, joyful light, like midcentury vacation prints. Appeal to adults. Vary palette. No text anywhere, absolutely NO letters, numerals, watermarks or frames. Strict order, read left to right:
ROW ONE: striped beach umbrellas and colorful chairs on a sandy beach in a Mediterranean cove | a little frog on a lily pad surrounded by pink water lilies and dragonflies | a stone castle with turrets on a misty hill by a lake with a rowing boat.
ROW TWO: a bright yellow bicycle leaning on white garden fence with hollyhocks and climbing roses | brightly glowing green aurora and stars over snowy blue fjord with tiny orange cabins | ripe oranges on a blossoming fruit tree with a picnic basket on gingham cloth below.
ROW THREE: an old-fashioned white river paddle steamer with red paddle wheel on sunny river | two bright blue songbirds at a wooden birdhouse with sunflowers | a wooden working watermill in summer forest with sparkling brook and trout.
```

### Objects 1

```text
Use case: game-asset. Create one perfect square game SPRITE SHEET on TRANSPARENT BACKGROUND, exactly 5 columns and 5 rows with 25 isolated large cutout illustrations, one item per equal invisible square cell, centered at exactly 10%,30%,50%,70%,90% in both dimensions. Transparent padding around each item. Every item fits in its own box with air around all four sides. No touching, no gridlines or dividers, no background. High contrast, friendly but mature gouache storybook style, painterly vintage grocery book illustration, saturated realistic colors and tactile detail, just enough depth and dimension to recognize each object at 70 pixels. No text, no labels, no numerals, no letters, no cast shadows. Strict order, from left to right:
row one: orange with leaf | green pear | small bunch of cherries | bright yellow lemon | two strawberries
row two: red tomato | dark green cucumber | yellow ear of corn | small broccoli crown | orange pumpkin
row three: Honey in lidded glass jar with honey dipper | golden croissant | stack of chocolate chip cookies | cream butter pat on saucer | pretzel
row four: Half watermelon wedge | pineapple | red bell pepper | brown potatoes | cluster of mushrooms
row five: halved avocado with pit | small bunch of blueberries | purple eggplant | yellow onion | white garlic bulb
```

### Objects 2

```text
Use case: game-asset. Create one perfect square game SPRITE SHEET on TRANSPARENT BACKGROUND, exactly 5 columns and 5 rows with 25 isolated large cutout illustrations, one item per equal invisible square cell, centered at exactly 10%,30%,50%,70%,90% in both dimensions. Transparent padding around each item. Every item fits in its own box with air around all four sides. No touching, no gridlines or dividers, no background. High contrast, friendly but mature gouache storybook style, painterly vintage grocery book illustration, saturated realistic colors and tactile detail, just enough depth and dimension to recognize each object at 70 pixels. No text, no labels, no numerals, no letters, no cast shadows. Strict order, from left to right:
row one: red vintage bicycle | gold pocket watch | classic black camera | purple umbrella | open blue suitcase
row two: teapot | flower bouquet in vase | single cupcake | striped mug | red oven mitt
row three: acoustic guitar | football (black and white soccer ball) | open book | green watering can | yellow straw hat
row four: small orange goldfish | blue butterfly | red ladybug | little green frog | blue songbird
row five: gold key | little red sailboat | blue anchor | conch shell | red and white beach ball
```
