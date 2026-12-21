<?php

// One original passage and three short recall questions for each Story Time day.
$question = static fn (string $prompt, array $choices, int $answer, string $explanation): array => compact('prompt', 'choices', 'answer', 'explanation');

return [
    [
        'title' => 'Through the Garden Fence',
        'text' => 'On Saturday, Alma was tying up her tomato plants when she heard a tiny clink. Beneath the leaves sat a blue teacup full of strawberries. A note tucked under the saucer read, “Your turn.” Alma knew that handwriting. She ate the berries, filled the cup with cherry tomatoes and slipped it through a gap in the fence. From next door came her sister’s familiar laugh.',
        'questions' => [
            $question('What did Alma find beneath the leaves?', ['A blue teacup', 'A white bowl', 'A green mug'], 0, 'A blue teacup and saucer made the little clink.'),
            $question('What did the note say?', ['“For you.”', '“Tea at four.”', '“Your turn.”'], 2, 'The note under the saucer said “Your turn.”'),
            $question('What did Alma send back through the fence?', ['Strawberries', 'Cherry tomatoes', 'Sweet peas'], 1, 'She ate the berries and shared her tomato harvest.'),
        ],
    ],
    [
        'title' => 'The Last Seat',
        'text' => 'When Theo boarded the number six bus, only one seat was free. A violin case rested on it. A woman in a yellow hat lifted the case onto her lap. As they crossed the river, Theo hummed a waltz. The woman opened her case and took out a photograph. There they were, sixteen years old, playing together in the school orchestra.',
        'questions' => [
            $question('What was on the last free seat?', ['A shopping bag', 'A violin case', 'A walking stick'], 1, 'The woman moved the violin case so Theo could sit.'),
            $question('Where did Theo hum a waltz?', ['On a river crossing', 'At the station', 'Beside a bakery'], 0, 'The bus was crossing the river when Theo hummed.'),
            $question('How did Theo and the woman know each other?', ['They lived next door', 'They took a dance class', 'They played in the school orchestra'], 2, 'A photograph showed them playing together at sixteen.'),
        ],
    ],
    [
        'title' => 'Perfectly Crooked',
        'text' => 'Ruth baked gingerbread houses for the town fair. She made eleven straight and tall, but the last one leaned so far that its roof touched the table. Her grandson set a little candy bicycle against the wall and drew a hill in the icing. By noon, the crooked house was the first one sold.',
        'questions' => [
            $question('How many houses stood straight and tall?', ['Twelve', 'Ten', 'Eleven'], 2, 'Eleven houses stood straight. The last one leaned.'),
            $question('What did Ruth’s grandson put beside the wall?', ['A sugar tree', 'A candy bicycle', 'A tiny sled'], 1, 'He leaned a candy bicycle against the wall.'),
            $question('Which house sold first at the fair?', ['The tallest one', 'The one with a red door', 'The crooked one'], 2, 'Someone bought the crooked house by noon.'),
        ],
    ],
    [
        'title' => 'A Second Verse',
        'text' => 'On the last Friday of each month, Luis played piano in the train station. He always finished with the same lullaby. One evening, a passenger sang a second verse Luis had never heard. She wrote the words on the back of her ticket and handed it to him just before the train left for Boston.',
        'questions' => [
            $question('When did Luis play at the station?', ['On the last Friday of each month', 'Every Monday morning', 'Every other Saturday'], 0, 'Luis played once a month on the last Friday.'),
            $question('What did the passenger add to the lullaby?', ['A new melody', 'A second verse', 'A whistle at the end'], 1, 'She sang words that were new to Luis.'),
            $question('Where did she write the extra words?', ['On the back of her ticket', 'In a notebook', 'On a napkin'], 0, 'She handed Luis the ticket before the train left.'),
        ],
    ],
    [
        'title' => 'The Red Flag',
        'text' => 'For weeks a small red flag appeared on the far side of the lake every morning. From the porch, Jo watched through binoculars. One foggy day the flag came right to her dock. A little wooden sailboat bobbed there with a message painted on the deck. “If found, please send me sailing again.” Jo waited for a breeze.',
        'questions' => [
            $question('What color was the flag Jo watched?', ['Green', 'Red', 'Orange'], 1, 'The red flag appeared across the lake.'),
            $question('How did Jo get a better look from her porch?', ['Through a camera', 'Through a telescope', 'Through binoculars'], 2, 'Jo kept her binoculars handy on the porch.'),
            $question('What did the message ask Jo to do?', ['Return the boat to shore', 'Paint the deck', 'Send the boat sailing again'], 2, 'The little boat was meant to keep sailing.'),
        ],
    ],
    [
        'title' => 'Half a Pair',
        'text' => 'At the laundromat, Nell found a single purple sock in her basket. She pinned it above the change machine. By the next week, five more lonely socks had joined it. The owner strung a clothesline across the window and hung a sign that said “Matchmakers welcome.” On Tuesday, Nell saw the purple pair go home on a toddler’s feet.',
        'questions' => [
            $question('Where did Nell pin the first sock?', ['By the door', 'Above the change machine', 'On a basket'], 1, 'The change machine marked the start of the collection.'),
            $question('How many more lonely socks appeared by the next week?', ['Five', 'Four', 'Three'], 0, 'Five socks joined the purple one.'),
            $question('Who wore the reunited pair home?', ['A toddler', 'The owner', 'Nell'], 0, 'Nell spotted the purple socks on a toddler’s feet.'),
        ],
    ],
    [
        'title' => 'The Night Shift',
        'text' => 'Every evening a black cat slipped through the open door of the print shop and sat beside the warm press. The printers called her Ink. One morning they found tiny paw prints across the first copy of the newspaper. Rather than throw it away, the editor framed it and hung it above her desk.',
        'questions' => [
            $question('Which name did the printers give the black cat?', ['Pepper', 'Midnight', 'Ink'], 2, 'The printers called their visitor Ink.'),
            $question('Where did the cat like to sit?', ['On a windowsill', 'Beside the warm press', 'In a paper bin'], 1, 'Ink settled beside the press each evening.'),
            $question('What did the editor do with the marked copy?', ['Framed it', 'Sold it', 'Recycled it'], 0, 'The print with paw marks went above the editor’s desk.'),
        ],
    ],
    [
        'title' => 'A Good Trade',
        'text' => 'Clara put a basket of pears beside her front gate with a sign inviting neighbors to take one. At supper she went out to collect the basket. Every pear was gone. In their place were a jar of honey, two warm rolls and a handwritten recipe for pear pie. “Next year,” she said, “I’m keeping a few.”',
        'questions' => [
            $question('What did Clara leave by the gate?', ['Pears', 'Peaches', 'Plums'], 0, 'She offered her neighbors a basket of pears.'),
            $question('Which gift came in a jar?', ['Jam', 'Pickles', 'Honey'], 2, 'The jar of honey sat beside the warm rolls.'),
            $question('What did the handwritten recipe explain how to make?', ['Fruit salad', 'Pear pie', 'Pear preserves'], 1, 'Clara would need to save some pears for the pie.'),
        ],
    ],
    [
        'title' => 'The Third Bell',
        'text' => 'The ferry captain rang the bell twice before leaving the island. That morning, a third, much smaller bell rang from a pile of luggage. A terrier poked its nose out of a canvas bag. His owner had been searching the pier for him. The little stowaway went home in her arms, still jingling.',
        'questions' => [
            $question('How many times did the captain ring the bell?', ['Three times', 'Once', 'Twice'], 2, 'Two rings came from the ferry bell.'),
            $question('What was hiding among the luggage?', ['A terrier', 'A kitten', 'A parrot'], 0, 'A little dog had climbed into a canvas bag.'),
            $question('Where had the owner been looking for her pet?', ['On the deck', 'On the pier', 'In the ticket office'], 1, 'The owner searched the pier before hearing the small bell.'),
        ],
    ],
    [
        'title' => 'The Spare Key',
        'text' => 'When Martin moved into his apartment, the landlord gave him two keys. One fit the front door. The smaller one opened a narrow cupboard in the hallway. Inside were twenty different umbrellas, each with a name on the handle. Martin added his green one. A week later, on the first rainy day, he finally met all his neighbors.',
        'questions' => [
            $question('What did the smaller key open?', ['A mailbox', 'A hallway cupboard', 'A garden gate'], 1, 'The narrow cupboard was in the hall.'),
            $question('What was written on each umbrella handle?', ['An apartment number', 'A person’s name', 'A street name'], 1, 'Each handle carried a name.'),
            $question('Which umbrella did Martin add?', ['A striped one', 'A black one', 'A green one'], 2, 'Martin put his green umbrella with the others.'),
        ],
    ],
    [
        'title' => 'One Foot Keeping Time',
        'text' => 'June took her folding chair to a concert in the park. Just as the band finished its last march, the sprinklers came on. The musicians ran for cover, laughing. June held her chair above her head and kept tapping one foot. The drummer picked up the rhythm from beneath the bandstand, and the concert went on for another ten minutes.',
        'questions' => [
            $question('What interrupted the end of the concert?', ['The sprinklers', 'A passing train', 'A power outage'], 0, 'Water sprayed across the park just after the march.'),
            $question('How did June shield herself?', ['With her folding chair', 'With a newspaper', 'With a raincoat'], 0, 'She held the chair overhead.'),
            $question('Which musician joined June’s rhythm?', ['The flutist', 'The bass player', 'The drummer'], 2, 'The drummer heard her foot tapping.'),
        ],
    ],
    [
        'title' => 'The Blue Ribbon',
        'text' => 'Eli entered a pie contest with a recipe his aunt had mailed him. He was so proud of the golden crust that he took a picture before carrying the pie to the hall. The pie came in fourth. A month later, the photograph won first prize at the county art show. Eli mailed the blue ribbon to his aunt.',
        'questions' => [
            $question('Who sent Eli the recipe?', ['His cousin', 'His aunt', 'His neighbor'], 1, 'The recipe arrived in the mail from his aunt.'),
            $question('What place did the pie itself earn?', ['First place', 'Second place', 'Fourth place'], 2, 'The pie finished fourth in the contest.'),
            $question('What won a blue ribbon at the art show?', ['A photograph of the pie', 'A painting of the hall', 'A drawing of the recipe'], 0, 'Eli’s picture of the golden crust won first prize.'),
        ],
    ],
    [
        'title' => 'The Empty Frame',
        'text' => 'At the flea market, Sal bought a gold frame with no picture in it. His niece held it up to the open kitchen window and called him over. A pair of cardinals sat on the fence, bright against the snow. Sal put two hooks above the window. Now his favorite picture changes with the seasons.',
        'questions' => [
            $question('Where did Sal buy the frame?', ['At a gallery', 'At a flea market', 'At a yard sale'], 1, 'Sal found the empty frame at the flea market.'),
            $question('What did Sal see on the snowy fence?', ['Two cardinals', 'Two blue jays', 'Two sparrows'], 0, 'A pair of bright cardinals filled the frame.'),
            $question('Where did Sal install the hooks?', ['Over the stove', 'Above the kitchen window', 'Beside the mirror'], 1, 'Sal wanted a changing view through the frame.'),
        ],
    ],
    [
        'title' => 'The Stamp Collector',
        'text' => 'When Mae closed her little bookstore, she invited her regular customers to take a souvenir. Her youngest customer, Ben, chose the rubber stamp that said “Paid.” A year later Mae ordered a box of peaches from his family’s orchard. Across the lid, in bright red ink, was a word she recognized at once.',
        'questions' => [
            $question('Which souvenir did Ben choose?', ['A wooden bookend', 'A brass bell', 'A rubber stamp'], 2, 'Ben took the shop’s stamp.'),
            $question('What did Mae order from the orchard?', ['A basket of apples', 'A bag of walnuts', 'A box of peaches'], 2, 'The peaches arrived in a box.'),
            $question('Which word would Mae have recognized?', ['“Paid”', '“Fresh”', '“Sold”'], 0, 'The old bookstore stamp said “Paid.”'),
        ],
    ],
    [
        'title' => 'A Very Small Parade',
        'text' => 'The town parade was canceled because the bridge was being repaired. Still, at nine sharp, a girl in a silver cape marched down the sidewalk playing a kazoo. Three children joined her on scooters. Then came Mr. Lee, pushing his empty wheelbarrow with a flag tied to each handle. He’d always wanted to drive a float.',
        'questions' => [
            $question('Why was the town parade canceled?', ['The bridge needed repairs', 'A storm was coming', 'The band was away'], 0, 'Workers were repairing the bridge.'),
            $question('What instrument did the girl play as she marched?', ['A trumpet', 'A drum', 'A kazoo'], 2, 'The girl in the silver cape led with a kazoo.'),
            $question('How did Mr. Lee decorate his wheelbarrow?', ['With flowers', 'With a flag on each handle', 'With paper stars'], 1, 'Two flags turned his wheelbarrow into a float.'),
        ],
    ],
    [
        'title' => 'The Puzzle Table',
        'text' => 'All winter, guests at the lodge worked on a thousand-piece puzzle of a mountain lake. By March, one corner of the sky was still missing. After the snow melted, the gardener spotted a scrap of blue in a robin’s nest. The manager took a picture of the nest and placed it beside the puzzle with a little arrow pointing up.',
        'questions' => [
            $question('What scene did the guests piece together?', ['A city street', 'A mountain lake', 'A seaside village'], 1, 'The puzzle showed a lake in the mountains.'),
            $question('Which part of the picture was missing?', ['A corner of the sky', 'A patch of water', 'A pine tree'], 0, 'A blue piece of sky was missing.'),
            $question('Who spotted the scrap of blue outside?', ['A guest', 'The manager', 'The gardener'], 2, 'The gardener found a clue in a robin’s nest.'),
        ],
    ],
    [
        'title' => 'First Light',
        'text' => 'Grace wanted to watch the sunrise from the hill behind her house. She packed a thermos of cocoa and set the alarm for five. Halfway up the hill, she heard her brother call out, “Save me a seat.” At the top they shared the cocoa and watched a bank of thick gray clouds slowly turn pink.',
        'questions' => [
            $question('What time did Grace set on her alarm?', ['Five in the morning', 'Four in the morning', 'Six in the morning'], 0, 'She set her alarm for five.'),
            $question('Who caught up with Grace on the hill?', ['Her brother', 'Her husband', 'Her father'], 0, 'Her brother called for her to save him a seat.'),
            $question('What color did the clouds turn?', ['Pink', 'Gold', 'Purple'], 0, 'The gray clouds slowly turned pink.'),
        ],
    ],
    [
        'title' => 'A Name for the Boat',
        'text' => 'The twins spent a summer fixing an old rowboat. Kit wanted to name it after their dog, Pepper. Rose held out for their cat, Olive. On launch day their grandfather arrived with a paintbrush, a can of black paint and a picture of a pizza. The twins looked at each other and laughed. By lunchtime the boat was called Extra Cheese.',
        'questions' => [
            $question('What kind of boat did the twins repair?', ['A sailboat', 'A rowboat', 'A speedboat'], 1, 'They spent the summer working on an old rowboat.'),
            $question('Which pet was named Olive?', ['The dog', 'The cat', 'The rabbit'], 1, 'Rose favored the name of their cat, Olive.'),
            $question('What name ended up on the boat?', ['Pepper and Olive', 'The Summer Twins', 'Extra Cheese'], 2, 'Their grandfather’s pizza picture inspired Extra Cheese.'),
        ],
    ],
    [
        'title' => 'The Quiet Hour',
        'text' => 'Each afternoon at two, the librarian wheeled a cart into the courtyard. On the top shelf she carried books. On the bottom shelf, wrapped in a towel, she carried a sleeping puppy. Readers who finished early were welcome to stay and turn pages for him. The puppy woke only for stories that mentioned dinner.',
        'questions' => [
            $question('When did the cart go outside?', ['At noon', 'At four in the afternoon', 'At two in the afternoon'], 2, 'The librarian made her trip at two.'),
            $question('Where was the sleeping puppy riding?', ['On a reader’s lap', 'On the bottom shelf', 'In a bicycle basket'], 1, 'The puppy slept on a towel beneath the books.'),
            $question('What word in a story might wake the puppy?', ['“Garden”', '“Walk”', '“Dinner”'], 2, 'He woke when he heard about dinner.'),
        ],
    ],
    [
        'title' => 'One More Chair',
        'text' => 'Nina set the table for eight and found she had only seven chairs. She borrowed a stool from the kitchen and sat there herself. Halfway through the soup, everyone burst out laughing. From her high perch she looked just like the judge in the family’s old courtroom play. Nina tapped her spoon twice and called for order.',
        'questions' => [
            $question('How many places did Nina set at dinner?', ['Seven', 'Eight', 'Nine'], 1, 'Nina set eight places at the table.'),
            $question('What did Nina bring in from the kitchen?', ['A folding chair', 'A small bench', 'A tall stool'], 2, 'The kitchen stool gave Nina a high perch.'),
            $question('Which character did Nina remind her family of?', ['A judge', 'A teacher', 'A queen'], 0, 'Her seat reminded everyone of a courtroom play.'),
        ],
    ],
    [
        'title' => 'The Traveling Scarf',
        'text' => 'Each sister knitted a stripe onto the same scarf, then mailed it to the next sister. Mira chose yellow for the desert sun. Fran added green for the forests near her house. By the time the scarf reached Leah on the coast, it was longer than her sofa. She finished it with a fringe the color of sea foam.',
        'questions' => [
            $question('How did the scarf travel between sisters?', ['Through the mail', 'By train with a cousin', 'In a suitcase'], 0, 'Each sister mailed the scarf to the next.'),
            $question('What inspired Fran’s green stripe?', ['A field of corn', 'Nearby forests', 'The ocean'], 1, 'Fran chose the color of the forests near her home.'),
            $question('How did Leah finish the scarf?', ['With a row of buttons', 'With a sea foam fringe', 'With yellow tassels'], 1, 'Leah added a fringe inspired by the coast.'),
        ],
    ],
    [
        'title' => 'The Wrong Turn',
        'text' => 'A detour took Amos past a little baseball field he hadn’t seen in forty years. He stopped to watch an inning. A foul ball landed on the grass beside him. When he threw it back, the coach called, “Still got that left arm, Amos!” It was his old catcher, now wearing glasses and a bright orange cap.',
        'questions' => [
            $question('What brought Amos back to the baseball field?', ['A class reunion', 'A team invitation', 'A detour'], 2, 'A detour took him past the familiar field.'),
            $question('Which arm did the coach recognize?', ['His left arm', 'His right arm', 'Neither arm'], 0, 'The coach called out about Amos’s left arm.'),
            $question('Who was the coach to Amos?', ['His former catcher', 'His old teacher', 'A neighbor from home'], 0, 'The two men had once played on the same team.'),
        ],
    ],
    [
        'title' => 'The Tea Towel',
        'text' => 'Aunt Dot had written her biscuit recipe on a flour sack. Years of washing had faded the writing until the last line was nearly gone. At the family picnic, everyone held the cloth up to the sun. Finally a small boy read the last instruction aloud. “Hide two for yourself.” Aunt Dot winked.',
        'questions' => [
            $question('Where had Aunt Dot written the recipe?', ['In a cookbook', 'On a flour sack', 'On a postcard'], 1, 'The recipe was written on a piece of cloth.'),
            $question('How did the family try to read the faded line?', ['They held it up to the sun', 'With a magnifying glass', 'With a flashlight'], 0, 'Sunlight helped them see the old writing.'),
            $question('How many biscuits did Aunt Dot suggest hiding?', ['One biscuit', 'Three biscuits', 'Two biscuits'], 2, 'The last line advised saving two for yourself.'),
        ],
    ],
    [
        'title' => 'The First Customer',
        'text' => 'On opening day, the new barber polished the mirror three times before anyone came in. His first customer was his former teacher, Miss Green. She took off her hat, sat in the big chair and handed him a pencil. “You left this in my classroom in 1972,” she said. The barber put it behind his ear and reached for the scissors.',
        'questions' => [
            $question('What did the barber polish while he waited?', ['His scissors', 'The door handle', 'The mirror'], 2, 'He polished the mirror three times.'),
            $question('Who came in for the first haircut?', ['His older sister', 'His former teacher', 'His landlord'], 1, 'Miss Green used to teach him.'),
            $question('What did Miss Green return after all those years?', ['A pencil', 'A comb', 'A ruler'], 0, 'The pencil had been left in a classroom in 1972.'),
        ],
    ],
    [
        'title' => 'The Missing Note',
        'text' => 'One Thursday, Omar tuned the upright piano at the dance studio. One key near the middle made a small squeak. He lifted the lid and saw a tiny toy mouse wedged against a string. The ballet teacher laughed. Her students had been looking for the smallest member of their cast since the winter recital.',
        'questions' => [
            $question('Where did Omar tune the piano that Thursday?', ['At a concert hall', 'At a dance studio', 'At a church'], 1, 'The upright piano belonged to the dance studio.'),
            $question('What noise came from the troublesome key?', ['A small squeak', 'A loud bang', 'A deep hum'], 0, 'The key near the middle squeaked.'),
            $question('What did Omar find inside the piano?', ['A toy mouse', 'A piece of ribbon', 'A silver button'], 0, 'The mouse from the recital was caught against a string.'),
        ],
    ],
    [
        'title' => 'The Chalk Line',
        'text' => 'Zelda drew a hopscotch grid on the sidewalk outside her café. Just before lunch, a man in a gray suit put down his briefcase, picked up a pebble and hopped all the way to ten. When he came in for his coffee, Zelda drew a tiny gold star on his paper cup.',
        'questions' => [
            $question('What did Zelda draw outside her café?', ['A treasure map', 'A hopscotch grid', 'A flower garden'], 1, 'A hopscotch game appeared on the sidewalk.'),
            $question('What did the man put down before playing?', ['His umbrella', 'His coat', 'His briefcase'], 2, 'He set down his briefcase and picked up a pebble.'),
            $question('Where did Zelda put the gold star?', ['On the sidewalk', 'On his sleeve', 'On his paper cup'], 2, 'Zelda decorated his coffee cup after he reached ten.'),
        ],
    ],
    [
        'title' => 'The Guest of Honor',
        'text' => 'For her ninetieth birthday, Bea asked for a ride on the town fire engine. She wore her best earrings and brought a bag of peppermint candies for the crew. As they passed the school, the children held up a banner that read “Happy Birthday, Coach!” Bea had taught nearly everyone in town to swim.',
        'questions' => [
            $question('Which ride did Bea ask for on her birthday?', ['A ride on a fire engine', 'A train ride', 'A carriage ride'], 0, 'Bea wanted a turn on the town fire engine.'),
            $question('What did Bea bring for the crew?', ['Chocolate cookies', 'Peppermint candies', 'A basket of apples'], 1, 'She packed a bag of peppermints.'),
            $question('What had Bea taught people in town?', ['How to dance', 'How to skate', 'How to swim'], 2, 'The children called their swimming teacher Coach.'),
        ],
    ],
    [
        'title' => 'A Letter in the Lining',
        'text' => 'At the tailor’s shop, Vera found an old envelope inside the torn lining of a brown coat. The address belonged to the bakery across the street. She took it across, and the baker opened it. Inside was an invitation to a wedding that had taken place thirty years earlier. The baker recognized the handwriting. “My wife and I made the cake,” he said.',
        'questions' => [
            $question('Which garment hid the envelope?', ['A gray suit', 'A velvet dress', 'A brown coat'], 2, 'Vera found the envelope inside the coat’s lining.'),
            $question('Where was the envelope supposed to go?', ['To the bakery', 'To the post office', 'To the town hall'], 0, 'The bakery was just across the street.'),
            $question('How had the baker and his wife helped at the wedding?', ['They played music', 'They made the cake', 'They arranged flowers'], 1, 'The baker remembered making the wedding cake together.'),
        ],
    ],
    [
        'title' => 'Rain on the Roof',
        'text' => 'When the rain began, the outdoor poetry reading moved into a bicycle shed. The drops on the tin roof drowned out every word. One poet put her papers away and tapped a slow rhythm on a bicycle seat. The audience answered with a chorus of tiny bicycle bells. It was the only poem that evening to get an encore.',
        'questions' => [
            $question('Where did the poetry reading move when it rained?', ['A greenhouse', 'A bicycle shed', 'A barn'], 1, 'Everyone crowded into the bicycle shed.'),
            $question('What made it hard to hear the poets?', ['Traffic in the street', 'A noisy crowd', 'Rain on the tin roof'], 2, 'The sound of raindrops covered the words.'),
            $question('How did the audience join in the poem?', ['They rang bicycle bells', 'They clapped their hands', 'They tapped their shoes'], 0, 'Little bells answered the poet’s rhythm.'),
        ],
    ],
    [
        'title' => 'The Mysterious Box',
        'text' => 'Eric’s birthday present arrived in a box so big he had to open it on the porch. Inside was a smaller box, and then another. In the very last box he found a brass key and a note telling him to look behind the garage. There stood his old bicycle, freshly painted and locked to the fence. His sons had spent all summer fixing it.',
        'questions' => [
            $question('Why did Eric open his present outside?', ['He liked the sunshine', 'The box was so big', 'The kitchen was crowded'], 1, 'Eric opened the huge box right on the porch.'),
            $question('What did Eric find with the note in the last box?', ['A brass key', 'A silver bell', 'A little compass'], 0, 'A key lay beside the note in the smallest box.'),
            $question('What had Eric’s sons worked on all summer?', ['An old car', 'A wooden gate', 'His bicycle'], 2, 'They fixed the bicycle and gave it fresh paint.'),
        ],
    ],
    [
        'title' => 'The Sound of Practice',
        'text' => 'During the first rehearsal of the year, the choir director put a glass jar beside the piano. Whenever anyone sang the wrong word, they dropped a marble into the jar. In April, the choir sang an entire concert without a single slip. The director tipped the marbles into a wooden box and used them to make the sound of ocean waves.',
        'questions' => [
            $question('What went into the glass jar after a wrong word?', ['A marble', 'A penny', 'A bead'], 0, 'Each slip added one marble to the jar.'),
            $question('When did the choir sing a flawless concert?', ['In April', 'In March', 'In May'], 0, 'The mistake-free concert took place in April.'),
            $question('Which sound did the director make with the marbles?', ['Wind in the trees', 'A train on a track', 'Ocean waves'], 2, 'The marbles rolling in a wooden box sounded like waves.'),
        ],
    ],
    [
        'title' => 'Two Tickets',
        'text' => 'A retired conductor named Lou kept two train tickets in his wallet. They were for the same journey, fifty years apart. On the first trip he had traveled alone to take a new job. On the second, his granddaughter sat beside him. She was on her way to start work at the same station.',
        'questions' => [
            $question('How far apart were Lou’s two journeys?', ['Twenty years', 'Ten years', 'Fifty years'], 2, 'The tickets were dated fifty years apart.'),
            $question('Why had Lou made the first trip?', ['To visit family', 'To start a new job', 'To see the ocean'], 1, 'A new job brought Lou to the station.'),
            $question('Who sat beside Lou on the later trip?', ['His granddaughter', 'His daughter', 'His sister'], 0, 'Lou’s granddaughter was starting work at the same station.'),
        ],
    ],
    [
        'title' => 'The Last Page',
        'text' => 'Every night, Pam read one chapter of a mystery aloud to her husband. The night they reached the last chapter, the power went out. Pam found a flashlight. Her husband found a second copy of the book under his chair. He had been reading ahead for a week and still had the wrong suspect.',
        'questions' => [
            $question('What sort of book did Pam read aloud?', ['A travel guide', 'A mystery', 'A romance'], 1, 'They were trying to work out who the culprit was.'),
            $question('What did Pam find when the power failed?', ['A box of matches', 'A lantern', 'A flashlight'], 2, 'The flashlight let Pam keep reading.'),
            $question('What secret had her husband been keeping?', ['He knew the author', 'He had been reading ahead', 'He had lost the last page'], 1, 'He had his own copy tucked under the chair.'),
        ],
    ],
    [
        'title' => 'The Marble Steps',
        'text' => 'At the museum, a group of painters settled in front of a marble staircase. Every canvas soon showed the same steps, except one. On it, a dozen pairs of shoes climbed in a crooked line. “I started at the bottom,” the painter explained, “and a school group came along.”',
        'questions' => [
            $question('What feature of the museum were the painters facing?', ['A marble staircase', 'A stone fountain', 'A glass elevator'], 0, 'The group set up in front of the staircase.'),
            $question('What filled one canvas instead of steps?', ['A row of hats', 'Twelve pairs of shoes', 'A collection of bags'], 1, 'A dozen pairs of shoes climbed across the canvas.'),
            $question('Who came along as the artist began painting?', ['Tour guides', 'Other painters', 'A school group'], 2, 'The school group changed the artist’s view.'),
        ],
    ],
    [
        'title' => 'An Accidental Sail',
        'text' => 'Maeve took a basket of clean sheets across the harbor every morning to the island inn. One windy afternoon a white sheet escaped and landed on a fishing boat. That evening the fisherman met her at the ferry with the sheet neatly folded. Inside he had tucked a small drawing of his boat with a fine new sail.',
        'questions' => [
            $question('Where did Maeve deliver the clean sheets?', ['A small clinic', 'A beach café', 'An island inn'], 2, 'She crossed the harbor to the inn each morning.'),
            $question('Where did the wind carry a sheet?', ['Onto a fishing boat', 'Into a tree', 'Onto the pier'], 0, 'The wind dropped the sheet onto a boat.'),
            $question('What was tucked inside the folded sheet?', ['A brass key', 'A drawing of the boat', 'A thank-you card'], 1, 'The fisherman drew his boat with a new sail.'),
        ],
    ],
    [
        'title' => 'Music at the Diner',
        'text' => 'The old jukebox in the diner finally wore out on a Sunday morning. The cook put a stack of blank order slips beside it. “Write down what you’d like to hear,” she said. The first request came from a truck driver. By the time his pancakes arrived, everyone at the counter was humming his favorite tune.',
        'questions' => [
            $question('What stopped working on Sunday morning?', ['The jukebox', 'The coffee machine', 'The toaster'], 0, 'The diner’s old jukebox wore out.'),
            $question('How could customers request a song?', ['Ask the cashier', 'Put a coin in a jar', 'Write it on an order slip'], 2, 'The cook left blank slips for song requests.'),
            $question('Who made the first musical request?', ['A truck driver', 'The cook', 'A bus driver'], 0, 'The man waiting for pancakes made the first request.'),
        ],
    ],
];
