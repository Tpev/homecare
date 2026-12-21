<?php

// Each group of three is one daily game. Each answer indexes its choices.
// Timeline events start in a deliberately mixed order.
$question = static fn (string $prompt, array $choices, int $answer, string $explanation, string $source): array => compact('prompt', 'choices', 'answer', 'explanation', 'source');
$event = static fn (int $year, string $label, string $source): array => compact('year', 'label', 'source');
$round = static fn (string $title, array $events, string $fact): array => compact('title', 'events', 'fact');

// Shared reference tables. Award dates refer to the ceremony, not the release.
$statehood = 'https://statesymbolsusa.org/symbol-official-item/national-us/statehood-date/date-statehood';
$post = 'https://about.usps.com/who/profile/history/significant-dates.htm';
$whiteHouse = 'https://guides.loc.gov/presidents-portraits/chronological';
$parks = 'https://www.nps.gov/subjects/npscelebrates/park-annivesaries.htm';
$archives = 'https://www.archives.gov/milestone-documents/list';
$royals = 'https://www.royal.uk/kings-and-queens-1066';
$europe = 'https://european-union.europa.eu/principles-countries-history/eu-countries_en';
$summerGames = 'https://www.topendsports.com/events/summer/hosts/list.html';
$tennis = 'https://www.topendsports.com/events/tennis-grand-slam/us-open/winners-women.htm';
$computers = 'https://www.computerhistory.org/timeline/computers/';
$baseball = 'https://www.mlb.com/postseason/history/world-series';
$winterGames = 'https://www.topendsports.com/events/winter/hosts/index.htm';
$software = 'https://www.computerhistory.org/timeline/software-languages/';
$hockey = 'https://www.nhl.com/news/topic/playoffs/nhl-stanley-cup-champions-winners-complete-list-287705398';
$voyager = 'https://science.nasa.gov/mission/voyager/voyager-2/';
$worldCup = 'https://www.topendsports.com/events/worldcupsoccer/winners.htm';
$basketball = 'https://www.nba.com/news/history-nba-champions';
$games = 'https://www.museumofplay.org/video-game-history-timeline/';
$networks = 'https://www.computerhistory.org/timeline/networking-the-web/';
$peace = 'https://www.nobelpeaceprize.org/nobel-peace-prize/about-the-nobel-peace-prize/women-laureates';
$grammys = 'https://www.grammy.com/awards/categories/album-of-the-year/';
$tonys = 'https://www.tonyawards.com/winners/year/any/category/musical/show/any/';
$disney = 'https://www.disneyanimation.com/films/';
$pixar = 'https://www.pixar.com/feature-films';
$pulitzers = 'https://www.pulitzer.org/prize-winners-by-category/219';
$newbery = 'https://www.ala.org/sites/default/files/2026-03/newbery-medals-honors-1922-present.pdf#page=1';
$candies = 'https://www.history.com/articles/iconic-american-candies';
$tv = 'https://www.pbs.org/wgbh/americanexperience/features/bigdream-tv-milestones/';
$railroad = 'https://www.up.com/about-us/history/chronology';
$ford = 'https://www.thehenryford.org/collections/explore/popular-research-topics/ford-motor-co-chronology-1903-2003';
$indy = 'https://www.indianapolismotorspeedway.com/events/indy500/history/historical-stats/race-stats/summaries/indianapolis-500-race-winners';

return [
    'historyQuiz' => [
        $question(
            'In a 1938 radio drama, news bulletins reported visitors from Mars. Which story was on the air?',
            ['The Time Machine', 'The Invisible Man', 'The War of the Worlds'], 2,
            'Orson Welles staged The War of the Worlds as a series of news reports. Some listeners thought the reports were real.',
            'https://blogs.loc.gov/loc/2016/10/lcm-page-from-the-past-war-of-the-worlds/',
        ),
        $question(
            'When Apollo 11 reached the Moon in 1969, which bird gave the lunar lander its name?',
            ['Falcon', 'Eagle', 'Hawk'], 1,
            'Neil Armstrong radioed Houston from the Moon with the words “The Eagle has landed.”',
            'https://www.nasa.gov/history/55-years-ago-apollo-11s-one-small-step-one-giant-leap/',
        ),
        $question(
            'Which music player put up to 1,000 songs in your pocket when Apple introduced it in 2001?',
            ['iPod', 'Walkman', 'Discman'], 0,
            'The first iPod had a scroll wheel so you could browse your music with one thumb.',
            'https://www.apple.com/newsroom/2001/10/23Apple-Presents-iPod/',
        ),

        $question(
            'What kind of building became the first Ben & Jerry’s ice cream shop in 1978?',
            ['A firehouse', 'A movie theater', 'A gas station'], 2,
            'The renovated station opened for scoops in Burlington, Vermont, in May.',
            'https://www.benjerry.com/whats-new/archive/2016/18-fun-firsts',
        ),
        $question(
            'What number did Major League Baseball retire across the league in honor of Jackie Robinson?',
            ['7', '23', '42'], 2,
            'Robinson wore 42 with the Brooklyn Dodgers. The league retired it in 1997.',
            'https://baseballhall.org/discover-more/stories/inside-pitch/jackie-robinson-number-retired-throughout-baseball',
        ),
        $question(
            'What does the Statue of Liberty hold high in her right hand?',
            ['A torch', 'A flag', 'A book'], 0,
            'Her left hand holds a tablet, while the torch shines above New York Harbor.',
            'https://www.nps.gov/stli/learn/statue-of-liberty-facts.htm',
        ),

        $question(
            'Which new Ford could visitors ride in at the 1964 New York World’s Fair?',
            ['Mustang', 'Thunderbird', 'Bronco'], 0,
            'The Magic Skyway ride put visitors in a Mustang convertible for a trip through time.',
            'https://corporate.ford.com/corporate/corporate/articles/history/mustang-worlds-fair/',
        ),
        $question(
            'Who painted the swirling sky in The Starry Night in 1889?',
            ['Pablo Picasso', 'Vincent van Gogh', 'Salvador Dalí'], 1,
            'Van Gogh painted the moon and the bright planet Venus in the sky over Saint-Rémy.',
            'https://www.moma.org/collection/works/79802',
        ),
        $question(
            'Which state earned the nickname “The First State” in 1787?',
            ['Georgia', 'Virginia', 'Delaware'], 2,
            'Delaware came first on December 7. Pennsylvania followed five days later.',
            $statehood,
        ),

        $question(
            'Which peak did Edmund Hillary and Tenzing Norgay reach together in 1953?',
            ['Kilimanjaro', 'Mount Everest', 'Mount Fuji'], 1,
            'They reached the summit on May 29, the first people known to have done so.',
            'https://www.history.com/this-day-in-history/May-29/hillary-and-tenzing-reach-everest-summit',
        ),
        $question(
            'Which children’s television show first aired in 1969?',
            ['Sesame Street', 'Captain Kangaroo', 'The Electric Company'], 0,
            'Sesame Street made its TV debut the same year audiences watched the first walk on the Moon.',
            $tv,
        ),
        $question(
            'Bill Anders took the famous Earthrise photo in 1968. What was his spacecraft circling?',
            ['Mars', 'Venus', 'The Moon'], 2,
            'The Apollo 8 photo shows Earth rising beyond the Moon’s surface.',
            'https://science.nasa.gov/resource/apollo-8s-iconic-earthrise/',
        ),

        $question(
            'Who did the Continental Congress put in charge of the mail in 1775?',
            ['Paul Revere', 'Benjamin Franklin', 'John Hancock'], 1,
            'Congress named Franklin the first postmaster general.',
            $post,
        ),
        $question(
            'In 1891, James Naismith needed an indoor game for the winter. What did he invent?',
            ['Basketball', 'Volleyball', 'Badminton'], 0,
            'Naismith taught at a school in Springfield, Massachusetts, where long winters kept students inside.',
            'https://springfield.edu/about/birthplace-of-basketball',
        ),
        $question(
            'What pen name did Samuel Clemens borrow from Mississippi River slang?',
            ['O. Henry', 'Mark Twain', 'Lewis Carroll'], 1,
            'Clemens used the river expression as the name on his books.',
            'https://guides.loc.gov/world-of-1898/mark-twain',
        ),

        $question(
            'When Alexander Graham Bell tested his telephone in 1876, whom did he call over?',
            ['Mr. Watson', 'Mr. Morse', 'Mr. Edison'], 0,
            'Bell wanted his assistant Thomas Watson to come and see him.',
            'https://www.loc.gov/item/today-in-history/march-10/',
        ),
        $question(
            'In India, what gives the Taj Mahal its pale glow?',
            ['Chalk', 'White marble', 'Painted cedar'], 1,
            'Emperor Shah Jahan ordered this marble memorial in Agra in memory of his wife.',
            'https://whc.unesco.org/en/list/252',
        ),
        $question(
            'Who sang “Over the Rainbow” in the 1939 film The Wizard of Oz?',
            ['Ginger Rogers', 'Shirley Temple', 'Judy Garland'], 2,
            'Garland sang the ballad in the movie, and the song went on to win an Oscar.',
            'https://www.loc.gov/programs/national-recording-preservation-board/recording-registry/descriptions-and-essays/?loclr=blogloc',
        ),

        $question(
            'Which Halloween treat did a candy company once market as “chicken feed”?',
            ['Jelly beans', 'Caramel apples', 'Candy corn'], 2,
            'Goelitz used the farmyard nickname for the little kernel-shaped sweets.',
            $candies,
        ),
        $question(
            'Which first lady shared the White House with James Madison?',
            ['Abigail Adams', 'Dolley Madison', 'Martha Washington'], 1,
            'Dolley was first lady during Madison’s two terms, from 1809 to 1817.',
            $whiteHouse,
        ),
        $question(
            'At the 2008 Beijing Games, how many gold medals did swimmer Michael Phelps win?',
            ['Eight', 'Three', 'Five'], 0,
            'He won eight medals in Beijing, and every one was gold.',
            'https://www.olympics.com/ioc/news/michael-phelps-training-regimen-workut-diet',
        ),

        $question(
            'Which 1868 novel introduced readers to Meg, Jo, Beth and Amy?',
            ['The Secret Garden', 'Little Women', 'Jane Eyre'], 1,
            'Louisa May Alcott drew on her own family life to write about the four sisters.',
            'https://loc.gov/exhibits/books-that-shaped-america/1850-to-1900.html',
        ),
        $question(
            'What kind of space became the first workshop for Hewlett and Packard in 1939?',
            ['A barn', 'A ship’s cabin', 'A garage'], 2,
            'The two set up their company in a garage in Palo Alto, California.',
            $computers,
        ),
        $question(
            'Where was the Titanic headed on its first voyage in 1912?',
            ['San Francisco', 'New York City', 'Sydney'], 1,
            'The liner was built in Belfast for trips between Southampton and New York.',
            'https://www.noaa.gov/rms-titanic',
        ),

        $question(
            'Where did athletes gather in 1896 for the first modern Olympic Games?',
            ['Paris', 'London', 'Athens'], 2,
            'Greece welcomed the competitors to Athens for the revival of the Games.',
            $summerGames,
        ),
        $question(
            'Jazz great Louis Armstrong sang and played the cornet. What other brass instrument made him famous?',
            ['French horn', 'Tuba', 'Trumpet'], 2,
            'Armstrong’s trumpet playing helped shape American jazz in the early 20th century.',
            'https://guides.loc.gov/louis-and-lil/',
        ),
        $question(
            'In which country did Qin Shi Huang link old defenses to form part of a great wall?',
            ['China', 'Egypt', 'Spain'], 0,
            'Around 220 BC, the emperor joined sections of wall to guard against attacks from the north.',
            'https://whc.unesco.org/en/list/438',
        ),

        $question(
            'Where did Martin Luther King Jr. deliver his “I Have a Dream” speech in 1963?',
            ['Independence Hall', 'Lincoln Memorial', 'Capitol Rotunda'], 1,
            'On August 28, people crowded around the Lincoln Memorial for the March on Washington.',
            'https://www.archives.gov/press/exhibits/mlk.html',
        ),
        $question(
            'What first descended from a Times Square flagpole on New Year’s Eve in 1907?',
            ['A clock', 'A ball', 'A bell'], 1,
            'Crowds had celebrated there since 1904. The ball drop began three years later.',
            'https://www.timessquarenyc.org/nye/nye-history-times-square-ball',
        ),
        $question(
            'Which food did astronaut John Glenn squeeze from a tube in space?',
            ['Applesauce', 'Peanut butter', 'Mashed potatoes'], 0,
            'Glenn became the first American to eat in space. His food came in a tube like toothpaste.',
            'https://www.nasa.gov/history/space-station-20th-food-on-iss/',
        ),

        $question(
            'Which two states joined the Union on the very same day in 1889?',
            ['The Carolinas', 'The Dakotas', 'Ohio and Indiana'], 1,
            'North Dakota and South Dakota share a statehood date of November 2.',
            $statehood,
        ),
        $question(
            'Which sisters faced each other in the U.S. Open singles finals in both 2001 and 2002?',
            ['The Evert sisters', 'The Bondarenko sisters', 'The Williams sisters'], 2,
            'Venus Williams won the first final. Serena won the rematch a year later.',
            $tennis,
        ),
        $question(
            'What tool is the man holding in Grant Wood’s painting American Gothic?',
            ['A shovel', 'A pitchfork', 'An ax'], 1,
            'He grips a pitchfork beside a woman standing in front of a farmhouse.',
            'https://www.artic.edu/pdf/static/download-my-museum-tour.pdf-layout-6529.pdf#page=1',
        ),

        $question(
            'What grew on Alexander Fleming’s laboratory plate and led to his discovery of penicillin?',
            ['Mold', 'Moss', 'Algae'], 0,
            'In 1928, Fleming spotted mold on a plate where he was growing bacteria.',
            'https://www.nobelprize.org/uploads/2018/06/fleming-lecture.pdf#page=2',
        ),
        $question(
            'The Flavian Amphitheatre once hosted gladiators in Rome. What do we call it today?',
            ['The Colosseum', 'The Pantheon', 'The Parthenon'], 0,
            'The Colosseum still stands in the heart of Rome.',
            'https://colosseo.it/en/area/the-colosseum/',
        ),
        $question(
            'Which city welcomed the first Starbucks store in 1971?',
            ['Seattle', 'Chicago', 'Boston'], 0,
            'The store opened at Pike Place Market in Seattle.',
            'https://about.starbucks.com/uploads/2019/01/AboutUs-Timeline-1.26.17-1.pdf#page=1',
        ),

        $question(
            'Which color completes the title of George Gershwin’s 1924 work “Rhapsody in ___”?',
            ['Gold', 'Red', 'Blue'], 2,
            'Rhapsody in Blue had its first public performance at New York’s Aeolian Hall.',
            'https://www.loc.gov/item/video-10016/',
        ),
        $question(
            'In 1955, Rosa Parks refused to give up her seat on which form of transport?',
            ['A streetcar', 'A city bus', 'A commuter train'], 1,
            'Her arrest in Montgomery, Alabama, helped spark a boycott of the city’s buses.',
            'https://www.nps.gov/articles/montgomery-bus-boycott.htm',
        ),
        $question(
            'Brandi Chastain scored the winning penalty in the 1999 Women’s World Cup. In which sport?',
            ['Ice hockey', 'Water polo', 'Soccer'], 2,
            'Chastain’s kick gave the United States the win over China after two hours of scoreless play.',
            'https://www.ussoccer.com/history/us-soccer-as-host/1999-fifa-womens-world-cup',
        ),

        $question(
            'What game grew out of architect Alfred Butts’s idea of scoring words by the value of each letter?',
            ['Clue', 'Scrabble', 'Checkers'], 1,
            'Butts developed his word game during the Great Depression and licensed it in 1948.',
            'https://www.museumofplay.org/toys/scrabble/',
        ),
        $question(
            'Which small pointing device did Douglas Engelbart’s team demonstrate in 1968?',
            ['A laser pointer', 'A stylus for a tablet', 'A computer mouse'], 2,
            'The San Francisco audience also saw people edit text together and talk on video.',
            $networks,
        ),
        $question(
            'Where did Roald Amundsen and four companions make history in December 1911?',
            ['The North Pole', 'The summit of K2', 'The South Pole'], 2,
            'All five explorers stood at the South Pole on December 14.',
            'https://amundsen.mia.no/en/resource/roald-amundsens-life-briefly/',
        ),

        $question(
            'Which distance did Roger Bannister run in just under four minutes in 1954?',
            ['One kilometer', 'One mile', 'Two miles'], 1,
            'Bannister ran the mile in 3 minutes and 59.4 seconds, the first person to break four minutes.',
            'https://worldathletics.org/news/press-release/programme-first-sub-four-minute-mile-iaaf-her',
        ),
        $question(
            'Which famous portrait does the Louvre call La Joconde?',
            ['The Birth of Venus', 'Mona Lisa', 'Whistler’s Mother'], 1,
            'The museum identifies Leonardo da Vinci’s sitter as Lisa Gherardini.',
            'https://www.louvre.fr/decouvrir/les-parcours-de-visite/sur-les-pas-de-beyonce-et-de-jay-z/la-joconde-0',
        ),
        $question(
            'In 1913 the 17th Amendment let voters directly elect which officials?',
            ['U.S. senators', 'Supreme Court justices', 'Cabinet secretaries'], 0,
            'The change gave voters a direct say in who represented them in the Senate.',
            $archives,
        ),

        $question(
            'Emily Roebling helped oversee a bridge joining Manhattan and Brooklyn. Which river does it cross?',
            ['East River', 'Hudson River', 'Potomac River'], 0,
            'She stepped in during construction of the Brooklyn Bridge after her husband fell ill.',
            'https://www.history.com/articles/brooklyn-bridge-emily-roebling',
        ),
        $question(
            'Which country singer wrote both “Jolene” and “I Will Always Love You”?',
            ['Patsy Cline', 'Loretta Lynn', 'Dolly Parton'], 2,
            'Parton wrote both songs. Whitney Houston later recorded “I Will Always Love You.”',
            'https://lcweb2.loc.gov/static/programs/national-recording-preservation-board/documents/Coat-of-Many-Colors_Hamessley.pdf#page=1',
        ),
        $question(
            'How did NASA send greetings in 55 languages aboard the Voyager spacecraft?',
            ['On a cassette', 'On a CD', 'On a record'], 2,
            'Each spacecraft carries a golden record with voices, music and other sounds from Earth.',
            'https://science.nasa.gov/mission/voyager/golden-record-contents/greetings/',
        ),

        $question(
            'What discovery in 1799 carried the same message in three scripts?',
            ['The Dead Sea Scrolls', 'The Rosetta Stone', 'The Bayeux Tapestry'], 1,
            'Soldiers found the stone at Rashid in Egypt. It bears Greek, demotic and hieroglyphic writing.',
            'https://www.britishmuseum.org/sites/default/files/2022-10/Hieroglyphs_unlocking_ancient_Egypt_large_print_guide_The_British_Museum.pdf#page=22',
        ),
        $question(
            'Which NBA team won the title three years running from 2000 through 2002?',
            ['New York Knicks', 'Boston Celtics', 'Los Angeles Lakers'], 2,
            'The Lakers finished the streak by sweeping the New Jersey Nets in 2002.',
            $basketball,
        ),
        $question(
            'In New Jersey in 1933, where could moviegoers sit to watch a new kind of outdoor show?',
            ['In rowboats', 'In their cars', 'In cable cars'], 1,
            'The Camden Drive-In let people park and watch a movie from their own seats.',
            'https://www.history.com/this-day-in-history/june-6/first-drive-in-movie-theater-opens',
        ),

        $question(
            'What letter followed “Model” on the Ford that went on sale in 1908?',
            ['A', 'B', 'T'], 2,
            'Ford made the Model T available in October 1908 and kept it in production until 1927.',
            $ford,
        ),
        $question(
            'Which president returned to the White House in 1893 after four years away?',
            ['William McKinley', 'Grover Cleveland', 'William Howard Taft'], 1,
            'Benjamin Harrison served between Cleveland’s two terms.',
            $whiteHouse,
        ),
        $question(
            'What word does the bird repeat in Edgar Allan Poe’s 1845 poem The Raven?',
            ['Farewell', 'Nevermore', 'Tomorrow'], 1,
            'The raven’s one-word answer echoes through the poem.',
            'https://www.poetryfoundation.org/poems/48860/the-raven',
        ),

        $question(
            'Which duo won Album of the Year in 1971 for Bridge Over Troubled Water?',
            ['Simon & Garfunkel', 'Sonny & Cher', 'The Everly Brothers'], 0,
            'Paul Simon and Art Garfunkel shared the Grammy as performers and producers.',
            $grammys,
        ),
        $question(
            'Which famous cracked object once hung in Independence Hall?',
            ['Plymouth Rock', 'The Liberty Bell', 'The Rosetta Stone'], 1,
            'The bell hung there in the 1700s and early 1800s.',
            'https://www.nps.gov/places/000/liberty-bell-center.htm',
        ),
        $question(
            'Which team did the U.S. defeat in the 1980 hockey game nicknamed the “Miracle on Ice”?',
            ['Soviet Union', 'Finland', 'Canada'], 0,
            'The upset took place at the Lake Placid Winter Games.',
            'https://library.olympics.com/default/digitalCollection/DigitalCollectionAttachmentDownloadHandler.ashx?documentId=157284&parentDocumentId=30973#page=6',
        ),

        $question(
            'What metal did Levi Strauss & Co. use for the rivets on its early blue jeans?',
            ['Silver', 'Copper', 'Lead'], 1,
            'The 1873 jeans had a single back pocket and exposed copper rivets.',
            'https://www.levistrauss.com/2017/07/06/80-year-cover/',
        ),
        $question(
            'What was the name of the first artificial satellite to orbit Earth?',
            ['Sputnik 1', 'Voyager 1', 'Apollo 1'], 0,
            'The Soviet Union launched Sputnik 1 in October 1957.',
            'https://www.nasa.gov/history/dawn-of-the-space-age/',
        ),
        $question(
            'Which ship sailed from Spain in 1492 alongside the Niña and the Pinta?',
            ['Mayflower', 'Endeavour', 'Santa María'], 2,
            'Christopher Columbus commanded the three ships on a voyage that began in Palos.',
            'https://www.history.com/this-day-in-history/august-3/columbus-sets-sail',
        ),

        $question(
            'Which driver won the Indianapolis 500 in 1961, 1964, 1967 and 1977?',
            ['Dale Earnhardt', 'Richard Petty', 'A.J. Foyt'], 2,
            'Foyt waited a decade between his third and fourth wins at Indianapolis.',
            $indy,
        ),
        $question(
            'Which Belgian detective first appeared in Agatha Christie’s debut novel in 1920?',
            ['Hercule Poirot', 'Sherlock Holmes', 'Philip Marlowe'], 0,
            'The retired police officer made his first appearance in The Mysterious Affair at Styles.',
            'https://www.agathachristie.com/en/characters/hercule-poirot/facts-about-hercule-poirot',
        ),
        $question(
            'In 1994 the U.S. Postal Service did something new online. What did it launch?',
            ['A video channel', 'A public website', 'A phone app'], 1,
            'The website went live the year after the National Postal Museum opened.',
            $post,
        ),

        $question(
            'Which Egyptian landmark was built as a tomb for King Khufu?',
            ['The Great Pyramid', 'The Great Sphinx', 'The Temple of Luxor'], 0,
            'Khufu’s pyramid on the Giza Plateau originally stood over 146 meters tall.',
            'https://egymonuments.gov.eg/en/monuments/the-great-pyramid',
        ),
        $question(
            'Which cookies did Ruth Wakefield make famous at the Toll House Inn?',
            ['Oatmeal raisin', 'Gingersnaps', 'Chocolate chip'], 2,
            'The recipe spread as families sent chocolate chip cookies to soldiers during World War II.',
            'https://blogs.loc.gov/loc/2026/01/about-moms-chocolate-chip-cookie-recipe/',
        ),
        $question(
            'What did Tim Berners-Lee go on to invent after creating a program called Enquire?',
            ['The World Wide Web', 'The pocket calculator', 'The digital camera'], 0,
            'Enquire, written in 1980, helped lay the groundwork for the Web.',
            $networks,
        ),

        $question(
            'Who was known as a “conductor” on the Underground Railroad?',
            ['Amelia Earhart', 'Harriet Tubman', 'Clara Barton'], 1,
            'Tubman helped enslaved people escape to freedom before the Civil War.',
            'https://www.nps.gov/hatu/index.htm',
        ),
        $question(
            'Who won four gold medals at the 1936 Olympics in Berlin?',
            ['Carl Lewis', 'Jesse Owens', 'Usain Bolt'], 1,
            'Owens won all four of his gold medals at the same Summer Games.',
            'https://stillmed.olympics.com/media/Document%20Library/OlympicOrg/IOC/What-We-Do/Promote-Olympism/TOFCH/Arts-Culture/Hub/Our-Products/History_Summer_OG_EN.pdf#page=11',
        ),
        $question(
            'Who faced John F. Kennedy in the televised presidential debates of 1960?',
            ['Barry Goldwater', 'Richard Nixon', 'Hubert Humphrey'], 1,
            'The two candidates appeared in the first televised U.S. presidential debates that fall.',
            $tv,
        ),

        $question(
            'Which handheld system did Nintendo introduce in 1989?',
            ['Game Boy', 'GameCube', 'Wii'], 0,
            'Long battery life helped make the pocket-sized Game Boy popular.',
            $games,
        ),
        $question(
            'Which state came next after the original 13?',
            ['Vermont', 'Maine', 'Kentucky'], 0,
            'Vermont joined in 1791, a year before Kentucky became the 15th state.',
            $statehood,
        ),
        $question(
            'What did Ernő Rubik originally call the puzzle he built in 1974?',
            ['Magic Cube', 'Color Box', 'Twist Block'], 0,
            'The Hungarian design teacher’s invention later took his own name.',
            'https://www.museumofplay.org/toys/rubiks-cube/',
        ),

        $question(
            'Which painter created a water garden at Giverny and painted its lilies?',
            ['Claude Monet', 'Edgar Degas', 'Henri Matisse'], 0,
            'Monet’s Water Lilies went on display at the Orangerie in Paris in 1927.',
            'https://www.musee-orangerie.fr/en/whats-on/exhibitions/presentation/monet-painting-time',
        ),
        $question(
            'How many presidents did sculptor Gutzon Borglum choose to depict at Mount Rushmore?',
            ['Four', 'Three', 'Five'], 0,
            'He chose four to represent the first 150 years of American history.',
            'https://www.nps.gov/moru/learn/kidsyouth/student-guide.htm',
        ),
        $question(
            'Which pitcher threw a perfect game for the Yankees in the 1956 World Series?',
            ['Sandy Koufax', 'Nolan Ryan', 'Don Larsen'], 2,
            'Larsen faced the minimum 27 batters. None reached base.',
            $baseball,
        ),

        $question(
            'Which young truck driver recorded “That’s All Right” with Sam Phillips in 1954?',
            ['Buddy Holly', 'Roy Orbison', 'Elvis Presley'], 2,
            'Phillips caught Presley’s unrehearsed performance on July 5.',
            'https://www.history.com/this-day-in-history/july-5/elvis-presley-records-thats-all-right-mama',
        ),
        $question(
            'What did the Apollo 15 astronauts use to drive across the Moon?',
            ['A snowmobile', 'A lunar rover', 'A hovercraft'], 1,
            'David Scott and James Irwin explored the lunar surface in the rover in 1971.',
            'https://www.nasa.gov/mission/apollo-15/',
        ),
        $question(
            'Which program shares its name with the 1935 law passed during the Great Depression?',
            ['Medicare', 'Medicaid', 'Social Security'], 2,
            'The Social Security Act came 30 years before the law that created Medicare and Medicaid.',
            $archives,
        ),

        $question(
            'Nagano hosted the Winter Olympics in 1998. Which country welcomed the athletes?',
            ['Japan', 'South Korea', 'China'], 0,
            'Competitors gathered in Nagano in February for more than two weeks of winter sports.',
            $winterGames,
        ),
        $question(
            'Which seaside city inspired the property names on a classic U.S. Monopoly board?',
            ['Miami', 'Atlantic City', 'San Diego'], 1,
            'Players in Atlantic City, New Jersey, could recognize familiar names from around town.',
            'https://www.museumofplay.org/toys/monopoly/',
        ),
        $question(
            'Amelia Earhart made history flying solo across which ocean in 1932?',
            ['The Indian', 'The Arctic', 'The Atlantic'], 2,
            'She was the first woman to fly nonstop across the Atlantic on her own.',
            'https://airandspace.si.edu/collection-objects/amelia-earhart/nasm_A19500108000',
        ),

        $question(
            'Who took over the U.S. presidency from Richard Nixon in 1974?',
            ['Jimmy Carter', 'Lyndon Johnson', 'Gerald Ford'], 2,
            'Ford had become Nixon’s vice president the year before.',
            $whiteHouse,
        ),
        $question(
            'Which detective did Arthur Conan Doyle introduce in A Study in Scarlet in 1887?',
            ['Miss Marple', 'Sam Spade', 'Sherlock Holmes'], 2,
            'Doyle drew inspiration for his famously observant detective from a doctor he knew.',
            'https://www.history.com/articles/was-sherlock-holmes-based-on-a-real-person',
        ),
        $question(
            'What colorful school supplies did Binney & Smith offer in a box of eight in 1903?',
            ['Felt-tip markers', 'Crayola crayons', 'Gel pens'], 1,
            'The first set of Crayola crayons was designed to be safe and affordable for schoolchildren.',
            'https://www.crayola.com/FAQs/what-was-the-first-crayon-color-produced-FAQ',
        ),

        $question(
            'In which state did the Grand Canyon become a national park in 1919?',
            ['Utah', 'Colorado', 'Arizona'], 2,
            'The canyon in Arizona had been a national monument since 1908.',
            $parks,
        ),
        $question(
            'Which country won the men’s World Cup in the United States in 1994?',
            ['Brazil', 'Italy', 'Mexico'], 0,
            'Brazil and Italy finished level at 0–0 before Brazil won on penalties.',
            $worldCup,
        ),
        $question(
            'Billy Joel’s 1980 Grammy winner was named after a street. Which one?',
            ['52nd Street', '42nd Street', 'Sesame Street'], 0,
            'Billy Joel took home Album of the Year for 52nd Street.',
            $grammys,
        ),

        $question(
            'Who hit the first home run at the original Yankee Stadium in 1923?',
            ['Lou Gehrig', 'Joe DiMaggio', 'Babe Ruth'], 2,
            'Ruth’s three-run homer helped New York beat Boston on opening day.',
            'https://www.mlb.com/news/greatest-moments-at-old-yankee-stadium',
        ),
        $question(
            'Edward VIII’s reign began and ended in 1936. Who took the throne after him?',
            ['George VI', 'Henry VIII', 'Charles III'], 0,
            'George VI reigned from 1936 until 1952.',
            $royals,
        ),
        $question(
            'What drink started as a syrup made by Atlanta pharmacist John Pemberton in 1886?',
            ['Pepsi', 'Ginger ale', 'Coca-Cola'], 2,
            'Pemberton carried a jug of the syrup to Jacobs’ Pharmacy for a taste test.',
            'https://www.coca-colacompany.com/about-us/history/the-birth-of-a-refreshing-idea',
        ),

        $question(
            'Which photographer took the portrait known as Migrant Mother in California in 1936?',
            ['Dorothea Lange', 'Ansel Adams', 'Annie Leibovitz'], 0,
            'Lange photographed Florence Owens Thompson and her children in Nipomo.',
            'https://guides.loc.gov/migrant-mother',
        ),
        $question(
            'What did Eli Whitney’s cotton gin separate from the cotton fibers?',
            ['Water', 'Dye', 'Seeds'], 2,
            'Whitney’s patent drawing dates to March 1794.',
            'https://www.archives.gov/milestone-documents/patent-for-cotton-gin',
        ),
        $question(
            'Which two Steves posed with the Apple-1 computer in a 1976 photo?',
            ['Martin and Carell', 'Jobs and Wozniak', 'McQueen and Spielberg'], 1,
            'The Computer History Museum dates the portrait of Steve Jobs and Steve Wozniak to April 1976.',
            'https://www.computerhistory.org/revolution/personal-computers/17/300/1052',
        ),

        $question(
            'Which network brought Monday Night Football to television in 1970?',
            ['CBS', 'ABC', 'NBC'], 1,
            'ABC added a regular Monday evening football broadcast to the TV schedule.',
            $tv,
        ),
        $question(
            'Which Canadian team won the Stanley Cup every year from 1956 through 1960?',
            ['Toronto Maple Leafs', 'Montreal Canadiens', 'Vancouver Canucks'], 1,
            'Toe Blake coached Montreal to all five championships.',
            $hockey,
        ),
        $question(
            'Which pair of explorers was the subject of a secret message Jefferson sent Congress in 1803?',
            ['Lewis and Clark', 'Hillary and Norgay', 'Armstrong and Aldrin'], 0,
            'Jefferson sent the message about the expedition during his first term.',
            $archives,
        ),

        $question(
            'An 1880 patent in the National Archives shows Thomas Edison’s design for what?',
            ['A ballpoint pen', 'A sewing machine', 'An electric light bulb'], 2,
            'The Archives lists Edison’s light bulb among its milestone documents.',
            $archives,
        ),
        $question(
            'Which toy spring got a big boost from holiday demonstrations at Gimbels in 1945?',
            ['Hula Hoop', 'Yo-yo', 'Slinky'], 2,
            'The demonstrations in Philadelphia helped Richard James’s spring toy catch on.',
            'https://www.museumofplay.org/toys/slinky/',
        ),
        $question(
            'Which president signed the Pacific Railway Act to build a railroad across the country?',
            ['Abraham Lincoln', 'George Washington', 'Franklin Roosevelt'], 0,
            'The 1862 act called on the Union Pacific and Central Pacific to build the line.',
            $railroad,
        ),

        $question(
            'Which national park in Alaska includes what was once Mount McKinley National Park?',
            ['Acadia', 'Denali', 'Everglades'], 1,
            'The older park became part of Denali in 1980.',
            $parks,
        ),
        $question(
            'In 1895, what did the Lumière brothers show paying customers in a Paris café?',
            ['Color photographs', 'Television news', 'Moving pictures'], 2,
            'Their December screening took place at the Grand Café in Paris.',
            'https://www.history.com/this-day-in-history/december-28/first-commercial-movie-screened',
        ),
        $question(
            'A hundred years after the first modern Summer Games, which U.S. city hosted them in 1996?',
            ['Los Angeles', 'Atlanta', 'St. Louis'], 1,
            'The centennial Summer Olympics took place in Atlanta, Georgia.',
            $summerGames,
        ),

        $question(
            'Who served as Barack Obama’s vice president for both terms?',
            ['Joe Biden', 'Dick Cheney', 'Walter Mondale'], 0,
            'Biden held the job from 2009 to 2017.',
            $whiteHouse,
        ),
        $question(
            'Which luxury car company did Ford buy for $8 million in 1922?',
            ['Cadillac', 'Lincoln', 'Packard'], 1,
            'Edsel Ford became president of Lincoln after the purchase.',
            $ford,
        ),
        $question(
            'Which composer was born in Bonn in 1770?',
            ['Frédéric Chopin', 'Johann Sebastian Bach', 'Ludwig van Beethoven'], 2,
            'Beethoven’s birthplace was a house at number 20 on Bonngasse.',
            'https://internet.beethoven.de/en/exhibition/beethoven-on-postage-stamps/',
        ),

        $question(
            'The first Super Bowl aired live in 1967. Who beat the Kansas City Chiefs?',
            ['Green Bay Packers', 'Dallas Cowboys', 'Pittsburgh Steelers'], 0,
            'Green Bay won the game by a score of 35–10.',
            $tv,
        ),
        $question(
            'Which state joined the Union the year the War of 1812 began?',
            ['Missouri', 'Kansas', 'Louisiana'], 2,
            'Louisiana entered on April 30 as state number 18.',
            $statehood,
        ),
        $question(
            'Which candy bar started as a Chicago confection called Kandy Kake?',
            ['Baby Ruth', 'Milky Way', 'Butterfinger'], 0,
            'In 1921 the Curtiss Candy Company changed the recipe and gave it a new name.',
            $candies,
        ),

        $question(
            'Which 1977 television miniseries aired over eight nights on ABC in January?',
            ['Shōgun', 'Roots', 'The Thorn Birds'], 1,
            'ABC aired Roots from January 23 through January 30, drawing record audiences.',
            $tv,
        ),
        $question(
            'Four years after joining the European Union in 2004, which currency did Malta adopt?',
            ['Euro', 'Pound sterling', 'Swiss franc'], 0,
            'Malta joined the euro area in 2008, a year after entering the Schengen area.',
            $europe,
        ),
        $question(
            'With Lionel Messi on the field, which team beat France in the 2022 men’s World Cup final?',
            ['Argentina', 'Portugal', 'Germany'], 0,
            'The teams drew 3–3 before Argentina won the penalty shootout 4–2.',
            $worldCup,
        ),
    ],

    'rounds' => [
        $round('Taking flight', [
            $event(1903, 'The Wright Flyer takes off', 'https://www.nps.gov/places/12-12-seconds-that-changed-the-world.htm'),
            $event(1981, 'NASA launches its first space shuttle', 'https://www.nasa.gov/mission/sts-1/'),
            $event(1783, 'People first fly in a hot air balloon', 'https://loc.gov/exhibits/dreamofflight/dream-dream.html'),
        ], 'The balloon stayed aloft for 25 minutes. The Wright Flyer’s first flight lasted just 12 seconds.'),
        $round('Music on the move', [
            $event(2009, 'Spotify comes to mobile phones', 'https://newsroom.spotify.com/spotify-timeline/'),
            $event(1979, 'Sony introduces the cassette Walkman', 'https://www.sony.com/en/SonyInfo/CorporateInfo/History/sonyhistory-e.html'),
            $event(1984, 'The first portable CD player arrives', 'https://www.sony.com/en/SonyInfo/CorporateInfo/History/sonyhistory-e.html'),
        ], 'Just five years after the first Walkman, Sony made a portable player about the size of four CD cases stacked together.'),
        $round('Famous landmarks', [
            $event(1973, 'The Sydney Opera House opens', 'https://www.sydneyoperahouse.com/our-story/50-years-extraordinary-moments'),
            $event(1937, 'The Golden Gate Bridge opens', 'https://www.goldengate.org/bridge/history-research/statistics-data/faqs/'),
            $event(1889, 'The Eiffel Tower opens', 'https://www.toureiffel.paris/en/the-monument/history'),
        ], 'The Eiffel Tower welcomed visitors to the Paris World’s Fair nearly half a century before cars crossed the Golden Gate Bridge.'),

        $round('Family movie night', [
            $event(1994, 'The Lion King reaches theaters', $disney),
            $event(1937, 'Snow White and the Seven Dwarfs opens', $disney),
            $event(2013, 'Frozen opens', $disney),
        ], 'The first and last films arrived 76 years apart.'),
        $round('Summer Games in the Americas', [
            $event(1968, 'Mexico City hosts the Olympics', $summerGames),
            $event(1904, 'St. Louis hosts the Summer Games', $summerGames),
            $event(2016, 'Rio de Janeiro welcomes the Games', $summerGames),
        ], 'These host cities take us from the central U.S. all the way to Brazil.'),
        $round('A coast-to-coast journey', [
            $event(1959, 'Hawaii joins the U.S.', $statehood),
            $event(1820, 'Maine joins the Union', $statehood),
            $event(1850, 'California becomes a state', $statehood),
        ], 'Maine was state 23, California was 31 and Hawaii was 50.'),

        $round('Landing on Mars', [
            $event(2021, 'Perseverance reaches the Martian surface', 'https://science.nasa.gov/planetary-science/programs/mars-exploration/mission-timeline/'),
            $event(1997, 'Mars Pathfinder lands', 'https://science.nasa.gov/mission/mars-pathfinder/'),
            $event(1976, 'Viking 1 touches down', 'https://science.nasa.gov/mission/viking-1/'),
        ], 'Pathfinder arrived on the Fourth of July.'),
        $round('A letter’s journey', [
            $event(1918, 'Scheduled U.S. airmail begins', $post),
            $event(1847, 'The U.S. issues postage stamps', $post),
            $event(1963, 'ZIP codes arrive', $post),
        ], 'The first American stamps preceded ZIP codes by 116 years.'),
        $round('Album of the Year at the Grammys', [
            $event(1984, 'Michael Jackson wins for Thriller', $grammys),
            $event(2010, 'Taylor Swift wins for Fearless', $grammys),
            $event(1960, 'Sinatra wins for Come Dance with Me!', $grammys),
        ], 'Exactly half a century separates Sinatra’s win for this album and Swift’s.'),

        $round('Tennis champions in New York', [
            $event(1975, 'Chris Evert wins her first U.S. Open', $tennis),
            $event(2018, 'Naomi Osaka wins her first U.S. Open', $tennis),
            $event(1999, 'Serena Williams wins her first U.S. Open', $tennis),
        ], 'The last two champions in this list faced one another in Osaka’s winning final.'),
        $round('Three American first ladies', [
            $event(1933, 'Eleanor Roosevelt becomes first lady', $whiteHouse),
            $event(1789, 'Martha Washington becomes first lady', $whiteHouse),
            $event(1961, 'Jacqueline Kennedy becomes first lady', $whiteHouse),
        ], 'Only the last two held the role during the 20th century.'),
        $round('A Pulitzer bookshelf', [
            $event(1983, 'The Color Purple wins a Pulitzer', $pulitzers),
            $event(2007, 'The Road wins a Pulitzer', $pulitzers),
            $event(1953, 'The Old Man and the Sea wins a Pulitzer', $pulitzers),
        ], 'The authors were Ernest Hemingway, Alice Walker and Cormac McCarthy.'),

        $round('Little treats at the candy counter', [
            $event(1900, 'Hershey’s milk chocolate bar debuts', $candies),
            $event(1976, 'The Everlasting Gobstopper goes on sale', $candies),
            $event(1941, 'M&M’s arrive', $candies),
        ], 'Hershey’s bar had a 41-year head start on M&M’s.'),
        $round('From desktops to wrists', [
            $event(1984, 'The original Macintosh goes on sale', $computers),
            $event(2015, 'Apple Watch arrives', $computers),
            $event(2007, 'Apple releases the iPhone', $computers),
        ], 'A Super Bowl commercial introduced the Macintosh with a nod to George Orwell’s novel 1984.'),
        $round('Mountain parks', [
            $event(1915, 'Rocky Mountain National Park begins', $parks),
            $event(1929, 'Grand Teton National Park is created', $parks),
            $event(1899, 'Mount Rainier becomes a national park', $parks),
        ], 'These parks stretch from Washington to Colorado and Wyoming.'),

        $round('The young republic', [
            $event(1787, 'Delegates sign the U.S. Constitution', $archives),
            $event(1776, 'Congress adopts the Declaration of Independence', $archives),
            $event(1791, 'The Bill of Rights is ratified', $archives),
        ], 'Fifteen years separate the Declaration and the Bill of Rights.'),
        $round('Rock Hall headliners', [
            $event(1994, 'Elton John joins the Rock Hall', 'https://rockhall.com/inductees/classes/1994/'),
            $event(2020, 'Whitney Houston enters the Rock Hall', 'https://rockhall.com/inductees/classes/2020/'),
            $event(1986, 'Elvis Presley enters the Rock Hall', 'https://rockhall.com/inductees/classes/1986/'),
        ], 'Elvis and fellow pioneer Chuck Berry were in the same class.'),
        $round('World Series milestones', [
            $event(1969, 'The Mets win their first series', $baseball),
            $event(1949, 'The Yankees start a run of five straight titles', $baseball),
            $event(1992, 'Toronto wins its first series', $baseball),
        ], 'Toronto’s victory brought the title to Canada.'),

        $round('Broadway’s top musical Tony', [
            $event(2016, 'Hamilton wins', $tonys),
            $event(1983, 'Cats takes the prize', $tonys),
            $event(1957, 'My Fair Lady wins', $tonys),
        ], 'The gap between Cats and Hamilton was longer than the one between My Fair Lady and Cats.'),
        $round('Snow on three continents', [
            $event(2010, 'Vancouver holds the Winter Games', $winterGames),
            $event(1972, 'Sapporo hosts the Winter Games', $winterGames),
            $event(1924, 'Chamonix holds the Winter Games', $winterGames),
        ], 'The Games traveled from Europe to Asia to North America in this set.'),
        $round('Three crowns in England', [
            $event(1509, 'Henry VIII becomes king', $royals),
            $event(1837, 'Victoria begins her reign', $royals),
            $event(1066, 'William the Conqueror takes the throne', $royals),
        ], 'The gap from William to Henry was longer than the entire span from Henry to Victoria.'),

        $round('A view from orbit', [
            $event(2021, 'The James Webb Space Telescope launches', 'https://science.nasa.gov/mission/webb/fact-sheet/'),
            $event(1990, 'Hubble lifts off', 'https://science.nasa.gov/mission/hubble/overview/hubble-timeline/hubble-history-timeline-full-text/'),
            $event(2003, 'The telescope later named Spitzer launches', 'https://science.nasa.gov/mission/spitzer/'),
        ], 'Webb left Earth on Christmas Day.'),
        $round('Great Lakes states', [
            $event(1858, 'Minnesota becomes a state', $statehood),
            $event(1837, 'Michigan gains statehood', $statehood),
            $event(1803, 'Ohio joins the Union', $statehood),
        ], 'All three joined in the same century, 55 years apart from first to last.'),
        $round('On the small screen', [
            $event(1964, 'The Beatles perform on Ed Sullivan’s show', $tv),
            $event(1939, 'NBC televises the New York World’s Fair opening', $tv),
            $event(1951, 'I Love Lucy makes its debut', $tv),
        ], 'The Beatles appeared a quarter century after the fair broadcast.'),

        $round('Indianapolis winners', [
            $event(1969, 'Mario Andretti wins at Indy', $indy),
            $event(2001, 'Hélio Castroneves wins his first Indy 500', $indy),
            $event(1911, 'Ray Harroun wins the Indianapolis 500', $indy),
        ], 'Harroun’s winning car averaged just under 75 miles an hour.'),
        $round('Three names on U.S. currency', [
            $event(1861, 'Lincoln begins his presidency', $whiteHouse),
            $event(1829, 'Andrew Jackson takes office', $whiteHouse),
            $event(1801, 'Thomas Jefferson becomes president', $whiteHouse),
        ], 'Jefferson took office 60 years before Lincoln did.'),
        $round('The big prize at the Oscars', [
            $event(1966, 'The Sound of Music wins', 'https://www.oscars.org/oscars/ceremonies/1966'),
            $event(1998, 'Titanic wins', 'https://www.oscars.org/oscars/ceremonies/1998'),
            $event(1940, 'Gone with the Wind wins', 'https://www.oscars.org/oscars/ceremonies/1940'),
        ], 'Hattie McDaniel won the supporting actress Oscar for her role in Gone with the Wind.'),

        $round('Nobel Peace Prize recipients', [
            $event(2014, 'Malala Yousafzai shares the prize', 'https://www.nobelpeaceprize.org/laureates/2014'),
            $event(1931, 'Jane Addams receives the prize', $peace),
            $event(1979, 'Mother Teresa wins', $peace),
        ], 'Malala Yousafzai and Kailash Satyarthi shared the prize for championing children’s rights.'),
        $round('Making a digital page', [
            $event(1978, 'WordStar is created', $software),
            $event(1993, 'The PDF format arrives', $software),
            $event(1990, 'Photoshop goes on sale', $software),
        ], 'Brothers John and Thomas Knoll created Photoshop. The first version came out for the Macintosh.'),
        $round('Across the West', [
            $event(1902, 'Crater Lake National Park is created', $parks),
            $event(1933, 'White Sands is named a national monument', $parks),
            $event(1872, 'Yellowstone becomes a national park', $parks),
        ], 'New Mexico’s White Sands became a national park much later, in 2019.'),

        $round('The right to vote', [
            $event(1920, 'The 19th Amendment is ratified', $archives),
            $event(1965, 'The Voting Rights Act becomes law', $archives),
            $event(1870, 'The 15th Amendment is ratified', $archives),
        ], 'The two amendments were ratified exactly half a century apart.'),
        $round('Animated adventures', [
            $event(2017, 'Coco is released', $pixar),
            $event(1995, 'Toy Story reaches theaters', $pixar),
            $event(2003, 'Finding Nemo opens', $pixar),
        ], 'Finding Nemo arrived eight years after Toy Story and 14 years before Coco.'),
        $round('Championships on ice', [
            $event(1991, 'Pittsburgh wins its first Stanley Cup', $hockey),
            $event(1984, 'Edmonton wins its first Stanley Cup', $hockey),
            $event(2018, 'Washington wins its first Stanley Cup', $hockey),
        ], 'Pittsburgh’s team won again the following year.'),

        $round('Curtain up for a Tony', [
            $event(1977, 'Annie wins Best Musical', $tonys),
            $event(2003, 'Hairspray wins Best Musical', $tonys),
            $event(1951, 'Guys and Dolls wins Best Musical', $tonys),
        ], 'These Broadway victories are spaced exactly 26 years apart.'),
        $round('Flying past distant worlds', [
            $event(2015, 'New Horizons flies past Pluto', 'https://science.nasa.gov/mission/new-horizons/'),
            $event(1962, 'Mariner 2 flies past Venus', 'https://science.nasa.gov/mission/mariner-2/'),
            $event(1986, 'Voyager 2 passes Uranus', $voyager),
        ], 'The last encounter took the spacecraft within 7,800 miles of Pluto.'),
        $round('Joining the European family', [
            $event(1995, 'Austria joins the EU', $europe),
            $event(2013, 'Croatia joins the EU', $europe),
            $event(1973, 'Ireland joins the European Communities', $europe),
        ], 'Ireland joined four decades ahead of Croatia.'),

        $round('European summer stadiums', [
            $event(1960, 'Rome holds the Summer Games', $summerGames),
            $event(1928, 'Amsterdam hosts the Olympics', $summerGames),
            $event(1992, 'Barcelona hosts the Olympics', $summerGames),
        ], 'These three Summer Games were exactly 32 years apart each time.'),
        $round('From pony to phone', [
            $event(1860, 'The Pony Express starts running', $post),
            $event(2009, 'The Postal Service offers an iPhone app', $post),
            $event(1913, 'U.S. Parcel Post begins', $post),
        ], 'Parcel Post was already 96 years old when the app appeared.'),
        $round('Books that won the Newbery Medal', [
            $event(1994, 'The Giver takes the medal', $newbery),
            $event(1963, 'A Wrinkle in Time wins', $newbery),
            $event(2020, 'New Kid wins', $newbery),
        ], 'Madeleine L’Engle, Lois Lowry and Jerry Craft wrote these books.'),

        $round('Inside the computer room', [
            $event(1951, 'UNIVAC I reaches the U.S. Census Bureau', $computers),
            $event(1946, 'ENIAC is shown to the public', $computers),
            $event(1964, 'IBM announces the System/360', $computers),
        ], 'The first UNIVAC weighed 29,000 pounds and contained 5,200 vacuum tubes.'),
        $round('Southern statehood', [
            $event(1817, 'Mississippi joins the Union', $statehood),
            $event(1796, 'Tennessee becomes a state', $statehood),
            $event(1845, 'Florida gains statehood', $statehood),
        ], 'Tennessee entered the Union before the 19th century began.'),
        $round('Bands in the Rock Hall', [
            $event(2001, 'Queen enters the hall', 'https://rockhall.com/inductees/classes/2001/'),
            $event(1988, 'The Beatles join the hall', 'https://rockhall.com/inductees/classes/1988/'),
            $event(2010, 'ABBA is inducted', 'https://rockhall.com/inductees/classes/2010/'),
        ], 'The Beatles and The Supremes were inducted together.'),

        $round('Oscar nights to remember', [
            $event(2011, 'The King’s Speech wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/2011'),
            $event(1944, 'Casablanca takes the top award', 'https://www.oscars.org/oscars/ceremonies/1944'),
            $event(1973, 'The Godfather wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/1973'),
        ], 'Colin Firth also won the lead actor Oscar for The King’s Speech.'),
        $round('Men’s World Cup winners', [
            $event(1930, 'Uruguay wins the first tournament', $worldCup),
            $event(2010, 'Spain wins its first title', $worldCup),
            $event(1966, 'England beats West Germany in the final', $worldCup),
        ], 'Spain clinched its win over the Netherlands with a single goal in extra time.'),
        $round('From general to president', [
            $event(1953, 'Dwight Eisenhower enters the White House', $whiteHouse),
            $event(1869, 'Ulysses S. Grant becomes president', $whiteHouse),
            $event(1789, 'George Washington takes office', $whiteHouse),
        ], 'The three presidencies began in three different centuries.'),

        $round('Underground wonders', [
            $event(1986, 'Great Basin National Park is established', $parks),
            $event(1930, 'Carlsbad Caverns gains national park status', $parks),
            $event(1903, 'Wind Cave becomes a national park', $parks),
        ], 'Lehman Caves National Monument became part of Great Basin.'),
        $round('The sound of a Grammy', [
            $event(2012, 'Adele’s 21 wins Album of the Year', $grammys),
            $event(1987, 'Graceland wins Album of the Year', $grammys),
            $event(1972, 'Tapestry wins Album of the Year', $grammys),
        ], 'Carole King and Paul Simon won for the first two albums.'),
        $round('Small computers on the go', [
            $event(1996, 'The Palm Pilot makes its debut', $computers),
            $event(1991, 'Apple introduces the PowerBook', $computers),
            $event(2010, 'The iPad arrives in stores', $computers),
        ], 'The first PowerBook laptops used a built-in trackball to move the pointer.'),

        $round('Travel by rail', [
            $event(1941, 'Union Pacific’s Big Boy locomotive enters service', $railroad),
            $event(1971, 'Amtrak starts running passenger trains', $railroad),
            $event(1869, 'Railroad officials drive the golden spike', $railroad),
        ], 'The golden spike linked two rail lines at Promontory Summit, Utah.'),
        $round('Golden seasons in basketball', [
            $event(2019, 'Toronto wins its first NBA title', $basketball),
            $event(1991, 'Chicago wins its first NBA title', $basketball),
            $event(1977, 'Portland wins the NBA title', $basketball),
        ], 'Portland’s win came 14 years before Chicago’s and 42 years before Toronto’s.'),
        $round('Changing the map', [
            $event(1803, 'The Louisiana Purchase Treaty is signed', $archives),
            $event(1783, 'The Treaty of Paris ends the Revolutionary War', $archives),
            $event(1868, 'The U.S. issues its check for Alaska', 'https://www.archives.gov/milestone-documents/check-for-the-purchase-of-alaska'),
        ], 'The Treasury wrote a check for $7.2 million to pay for Alaska.'),

        $round('Meet the astronauts', [
            $event(1961, 'Alan Shepard flies in Freedom 7', 'https://www.nasa.gov/mission/mercury-redstone-3-freedom-7/'),
            $event(1983, 'Sally Ride flies into space', 'https://science.nasa.gov/people/sally-ride/'),
            $event(1965, 'Ed White makes a U.S. spacewalk', 'https://www.nasa.gov/former-astronaut-edward-h-white-ii/'),
        ], 'Shepard’s trip was a short flight above Earth. Ride went into orbit.'),
        $round('Crowning moments', [
            $event(1558, 'Elizabeth I takes the throne', $royals),
            $event(1714, 'George I begins his reign', $royals),
            $event(1189, 'Richard the Lionheart becomes king', $royals),
        ], 'Elizabeth I’s reign began nearly four centuries after Richard’s.'),
        $round('A Pulitzer for fiction', [
            $event(1961, 'To Kill a Mockingbird wins', $pulitzers),
            $event(2014, 'The Goldfinch wins', $pulitzers),
            $event(1988, 'Beloved wins', $pulitzers),
        ], 'Harper Lee’s win came 27 years before Toni Morrison’s. Donna Tartt followed 26 years later.'),

        $round('Winter in Norway and Russia', [
            $event(1952, 'Oslo hosts the Winter Games', $winterGames),
            $event(2014, 'Sochi welcomes winter athletes', $winterGames),
            $event(1994, 'Lillehammer hosts the Winter Games', $winterGames),
        ], 'Norway hosted both of the first two Games on this list.'),
        $round('A wider West', [
            $event(1876, 'Colorado joins the Union', $statehood),
            $event(1861, 'Kansas becomes a state', $statehood),
            $event(1912, 'Arizona gains statehood', $statehood),
        ], 'Colorado became the 38th state during America’s centennial year.'),
        $round('Magical trips to the movies', [
            $event(1989, 'The Little Mermaid opens', $disney),
            $event(2021, 'Encanto is released', $disney),
            $event(1950, 'Cinderella opens', $disney),
        ], 'Thirty-nine years separate the first two films and 32 years separate the last two.'),

        $round('Leading ladies of the Rock Hall', [
            $event(1987, 'Aretha Franklin is inducted', 'https://rockhall.com/inductees/classes/1987/'),
            $event(2019, 'Janet Jackson is inducted', 'https://rockhall.com/inductees/classes/2019/'),
            $event(1995, 'Janis Joplin enters the hall', 'https://rockhall.com/inductees/classes/1995/'),
        ], 'Aretha Franklin and Marvin Gaye were inducted in the same year.'),
        $round('Early video games', [
            $event(1984, 'Alexey Pajitnov creates Tetris', $games),
            $event(1980, 'Pac-Man appears in arcades', $games),
            $event(1972, 'Arcade Pong arrives', 'https://www.museumofplay.org/games/pong/'),
        ], 'Tetris would later travel in the pockets of Game Boy owners.'),
        $round('At the post office', [
            $event(1983, 'ZIP+4 codes appear', $post),
            $event(1855, 'Registered Mail begins in the U.S.', $post),
            $event(2007, 'The first Forever stamp goes on sale', $post),
        ], 'The extra four digits came 24 years before the Forever stamp.'),

        $round('Voices from the White House', [
            $event(1961, 'Eisenhower delivers his farewell address', $archives),
            $event(1790, 'Washington delivers his first annual message', 'https://www.archives.gov/legislative/features/sotu'),
            $event(1941, 'Roosevelt gives the Four Freedoms speech', $archives),
        ], 'Washington’s annual message started the tradition we now call the State of the Union.'),
        $round('TV hosts take the stage', [
            $event(1948, 'Ed Sullivan launches Toast of the Town', $tv),
            $event(1962, 'Johnny Carson takes over The Tonight Show', $tv),
            $event(1955, 'The $64,000 Question debuts', $tv),
        ], 'It took just 14 years to go from Sullivan’s debut to Carson’s first night as host.'),
        $round('Seven-game World Series', [
            $event(2016, 'The Cubs beat Cleveland', $baseball),
            $event(2001, 'Arizona beats the Yankees', $baseball),
            $event(1986, 'The Mets beat the Red Sox', $baseball),
        ], 'All three World Series went to a seventh game.'),

        $round('Three musicals in the spotlight', [
            $event(1975, 'The Wiz wins the musical Tony', $tonys),
            $event(1952, 'The King and I takes the musical Tony', $tonys),
            $event(1996, 'Rent wins the musical Tony', $tonys),
        ], 'The Wiz falls almost exactly halfway between the other two winners.'),
        $round('Voyager’s long journey', [
            $event(1989, 'Voyager 2 flies by Neptune', $voyager),
            $event(1977, 'Voyager 2 leaves Earth', $voyager),
            $event(1981, 'Voyager 2 passes Saturn', $voyager),
        ], 'Voyager 2 spent twelve years reaching its final planetary encounter.'),
        $round('A trio of vice presidents', [
            $event(2021, 'Kamala Harris takes the vice presidency', $whiteHouse),
            $event(1993, 'Al Gore becomes vice president', $whiteHouse),
            $event(1953, 'Richard Nixon becomes vice president', $whiteHouse),
        ], 'The presidents they served were Eisenhower, Clinton and Biden.'),

        $round('Summer Games across Asia', [
            $event(2008, 'Beijing hosts the Summer Games', $summerGames),
            $event(1964, 'Tokyo hosts Japan’s first Olympics', $summerGames),
            $event(1988, 'Seoul welcomes Olympic athletes', $summerGames),
        ], 'Each of these hosts was also its country’s capital.'),
        $round('Highways and homesteads', [
            $event(1956, 'The federal interstate highway law passes', $archives),
            $event(1933, 'The Tennessee Valley Authority is created', 'https://www.archives.gov/milestone-documents/tennessee-valley-authority-act'),
            $event(1862, 'Lincoln signs the Homestead Act', $archives),
        ], 'One job of the Tennessee Valley Authority was to control flooding on the Tennessee River.'),
        $round('Movie soundtracks at the Grammys', [
            $event(2002, 'O Brother, Where Art Thou? wins Album of the Year', $grammys),
            $event(1979, 'Saturday Night Fever wins Album of the Year', $grammys),
            $event(1994, 'The Bodyguard wins Album of the Year', $grammys),
        ], 'The Bee Gees helped produce the Saturday Night Fever album. Whitney Houston led The Bodyguard soundtrack.'),

        $round('Computers join the office', [
            $event(1983, 'Microsoft introduces Word', $software),
            $event(2001, 'Microsoft releases Windows XP', $software),
            $event(1979, 'VisiCalc brings spreadsheets to personal computers', $software),
        ], 'Microsoft tucked 450,000 disks with a trial version of Word into copies of PC World magazine.'),
        $round('Pacific shores', [
            $event(1959, 'Alaska gains statehood', $statehood),
            $event(1889, 'Washington becomes a state', $statehood),
            $event(1859, 'Oregon joins the Union', $statehood),
        ], 'A full century passed between statehood for Oregon and Alaska.'),
        $round('In the children’s library', [
            $event(2004, 'The Tale of Despereaux wins the Newbery', $newbery),
            $event(1979, 'The Westing Game wins the Newbery', $newbery),
            $event(1961, 'Island of the Blue Dolphins wins the Newbery', $newbery),
        ], 'Scott O’Dell, Ellen Raskin and Kate DiCamillo wrote these three medal winners.'),

        $round('Oscar winners across the decades', [
            $event(2020, 'Parasite wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/2020'),
            $event(1952, 'An American in Paris wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/1952'),
            $event(1977, 'Rocky wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/1977'),
        ], 'John G. Avildsen also took home the directing Oscar for Rocky.'),
        $round('The tennis trophy changes hands', [
            $event(1957, 'Althea Gibson wins her first U.S. singles title', $tennis),
            $event(2023, 'Coco Gauff wins the U.S. Open', $tennis),
            $event(1988, 'Steffi Graf beats Gabriela Sabatini in the U.S. final', $tennis),
        ], 'Gibson and Graf both won these finals in straight sets.'),
        $round('The national park idea', [
            $event(1906, 'Mesa Verde becomes a national park', $parks),
            $event(1910, 'Glacier National Park is established', $parks),
            $event(1890, 'Yosemite National Park is created', $parks),
        ], 'Just 20 years cover all three milestones in California, Colorado and Montana.'),

        $round('New faces in Washington', [
            $event(1977, 'Jimmy Carter begins his term', $whiteHouse),
            $event(1901, 'Theodore Roosevelt becomes president', $whiteHouse),
            $event(1929, 'Herbert Hoover takes office', $whiteHouse),
        ], 'Hoover took office 28 years after Roosevelt and 48 years before Carter.'),
        $round('At the animation studio', [
            $event(1967, 'The Jungle Book opens', $disney),
            $event(1998, 'Mulan reaches theaters', $disney),
            $event(1942, 'Bambi debuts in theaters', $disney),
        ], 'The Jungle Book premiered 25 years after Bambi.'),
        $round('Connected by wire', [
            $event(2004, 'Google goes public', $networks),
            $event(1933, 'Germany starts a telex network', $networks),
            $event(1976, 'Queen Elizabeth II sends her first email', $networks),
        ], 'The queen sent her email during a demonstration in Malvern, England.'),

        $round('An international peace prize', [
            $event(1905, 'Bertha von Suttner wins the Nobel Peace Prize', $peace),
            $event(2021, 'Maria Ressa shares the Nobel Peace Prize', $peace),
            $event(2004, 'Wangari Maathai wins the Nobel Peace Prize', 'https://www.nobelpeaceprize.org/laureates/2004'),
        ], 'Kenya’s Wangari Maathai was the first African woman to win the Nobel Peace Prize.'),
        $round('The South lifts the Stanley Cup', [
            $event(1999, 'Dallas wins its first Cup', $hockey),
            $event(2006, 'Carolina wins its first Cup', $hockey),
            $event(2004, 'Tampa Bay wins its first Cup', $hockey),
        ], 'Carolina’s win followed Tampa Bay’s by two years, with no Cup awarded in between.'),
        $round('Southern Europe and the euro', [
            $event(1999, 'Italy joins the euro area', 'https://economy-finance.ec.europa.eu/euro/eu-countries-and-euro/italy-and-euro_en'),
            $event(2008, 'Cyprus joins the euro area', $europe),
            $event(2001, 'Greece joins the euro area', $europe),
        ], 'In Italy the euro existed on paper for three years before people could spend euro coins and notes.'),

        $round('Exploring the solar system', [
            $event(2012, 'Curiosity lands on Mars', 'https://science.nasa.gov/planetary-science/programs/mars-exploration/mission-timeline/how-we-land-on-mars/'),
            $event(1965, 'Mariner 4 flies by Mars', 'https://science.nasa.gov/mission/mariner-4/'),
            $event(2004, 'Cassini enters Saturn’s orbit', 'https://science.nasa.gov/mission/cassini/faq/'),
        ], 'Mariner 4 sent back black-and-white pictures of a surface covered in craters.'),
        $round('On the doorstep', [
            $event(1950, 'U.S. home delivery drops to once daily', $post),
            $event(1863, 'Free city mail delivery begins in the U.S.', $post),
            $event(1896, 'Free rural delivery trials begin', $post),
        ], 'City delivery had a 33-year head start over rural trials.'),
        $round('Taking home a Tony', [
            $event(2006, 'Jersey Boys wins Best Musical', $tonys),
            $event(1980, 'Evita wins Best Musical', $tonys),
            $event(1958, 'The Music Man wins Best Musical', $tonys),
        ], 'Evita took the prize 22 years after The Music Man and 26 years before Jersey Boys.'),

        $round('Winter Games around the world', [
            $event(2022, 'Beijing hosts the Winter Games', $winterGames),
            $event(2002, 'Salt Lake City hosts the Winter Games', $winterGames),
            $event(1988, 'Calgary hosts the Winter Games', $winterGames),
        ], 'Beijing had already held a Summer Olympics.'),
        $round('Prairie states', [
            $event(1818, 'Illinois joins the Union', $statehood),
            $event(1867, 'Nebraska gains statehood', $statehood),
            $event(1846, 'Iowa becomes a state', $statehood),
        ], 'These neighbors joined in order from east to west.'),
        $round('Grammy nights for the bands', [
            $event(1978, 'Fleetwood Mac wins for Rumours', $grammys),
            $event(1968, 'The Beatles win for Sgt. Pepper’s', $grammys),
            $event(1988, 'U2 wins for The Joshua Tree', $grammys),
        ], 'All three took Album of the Year, ten years apart each time.'),

        $round('Prize novels', [
            $event(2017, 'The Underground Railroad wins a Pulitzer', $pulitzers),
            $event(1948, 'Tales of the South Pacific wins a Pulitzer', $pulitzers),
            $event(1986, 'Lonesome Dove wins a Pulitzer', $pulitzers),
        ], 'James Michener, Larry McMurtry and Colson Whitehead are the writers behind these titles.'),
        $round('New things to plug in', [
            $event(1982, 'The Commodore 64 arrives', $computers),
            $event(2007, 'Amazon releases its Kindle reader', $computers),
            $event(1998, 'The first iMac appears', $computers),
        ], 'The first iMac stood out for its curved, translucent shell.'),
        $round('Three presidents named James', [
            $event(1809, 'James Madison becomes president', $whiteHouse),
            $event(1857, 'James Buchanan begins his term', $whiteHouse),
            $event(1845, 'James Polk takes office', $whiteHouse),
        ], 'Polk and Buchanan came to office just 12 years apart.'),

        $round('Peace and service', [
            $event(1948, 'The Marshall Plan becomes law', $archives),
            $event(1961, 'The Peace Corps is created', $archives),
            $event(1945, 'Nations sign the United Nations Charter', $archives),
        ], 'All three steps came within 16 years of one another.'),
        $round('A Rock Hall reunion', [
            $event(1986, 'Ray Charles enters the hall', 'https://rockhall.com/inductees/classes/1986/'),
            $event(2010, 'Genesis joins the hall', 'https://rockhall.com/inductees/classes/2010/'),
            $event(1995, 'Led Zeppelin is inducted', 'https://rockhall.com/inductees/classes/1995/'),
        ], 'Genesis shared its induction year with The Hollies.'),
        $round('Men’s soccer on home soil', [
            $event(1934, 'Italy wins as host', $worldCup),
            $event(1998, 'France wins on home turf', $worldCup),
            $event(1978, 'Argentina lifts the trophy at home', $worldCup),
        ], 'France beat Brazil by three goals in its home final.'),

        $round('Broadway hits', [
            $event(1965, 'Fiddler on the Roof wins Best Musical', $tonys),
            $event(2008, 'In the Heights wins Best Musical', $tonys),
            $event(1987, 'Les Misérables wins Best Musical', $tonys),
        ], 'The first two Tony Awards were 22 years apart and the next two were 21 years apart.'),
        $round('Living and working in space', [
            $event(1962, 'John Glenn orbits Earth', 'https://www.nasa.gov/mission/mercury-atlas-6-friendship-7/'),
            $event(1958, 'The U.S. launches Explorer 1', 'https://www.nasa.gov/history/monograph10/key.html'),
            $event(1998, 'Zarya, the first ISS module, launches', 'https://www.nasa.gov/history/space-station-20th-historical-origins-of-iss/'),
        ], 'Four decades separate the U.S. satellite and the start of International Space Station assembly.'),
        $round('The British throne', [
            $event(1760, 'George III takes the throne', $royals),
            $event(1910, 'George V becomes king', $royals),
            $event(1702, 'Queen Anne begins her reign', $royals),
        ], 'One hundred and fifty years separate the accessions of the two Georges.'),

        $round('NBA titles in Texas and Florida', [
            $event(2011, 'Dallas wins its first NBA championship', $basketball),
            $event(2006, 'Miami wins its first NBA championship', $basketball),
            $event(1994, 'Houston wins its first NBA championship', $basketball),
        ], 'Dallas beat Miami, the team that had beaten it five years earlier.'),
        $round('From the mailbag', [
            $event(2004, 'Priority Mail introduces a flat-rate box', $post),
            $event(1992, 'Self-stick stamps go nationwide in the U.S.', $post),
            $event(1873, 'U.S. postal cards appear', $post),
        ], 'The cards predated the flat-rate box by more than 130 years.'),
        $round('More popcorn, please', [
            $event(2009, 'Up reaches cinemas', $pixar),
            $event(2020, 'Soul is released', $pixar),
            $event(1998, 'A Bug’s Life opens in theaters', $pixar),
        ], 'Pixar released these three movies at intervals of 11 years.'),

        $round('From code to music', [
            $event(2001, 'Apple launches iTunes', $software),
            $event(1964, 'Dartmouth’s BASIC language is created', $software),
            $event(1991, 'The Linux kernel is released', $software),
        ], 'Linus Torvalds was a university student in Finland when he released his first version of Linux.'),
        $round('Flags over the Southwest', [
            $event(1907, 'Oklahoma gains statehood', $statehood),
            $event(1845, 'Texas becomes a state', $statehood),
            $event(1896, 'Utah enters the Union', $statehood),
        ], 'Texas was the 28th state and Oklahoma the 46th.'),
        $round('A Grammy for the album', [
            $event(2025, 'Beyoncé wins for Cowboy Carter', $grammys),
            $event(1977, 'Stevie Wonder wins for Songs in the Key of Life', $grammys),
            $event(1993, 'Eric Clapton wins for Unplugged', $grammys),
        ], 'Clapton’s win came 16 years after Wonder’s and 32 years before Beyoncé’s.'),

        $round('Newbery Medal favorites', [
            $event(1999, 'Holes wins the medal', $newbery),
            $event(1970, 'Sounder earns the medal', $newbery),
            $event(2013, 'The One and Only Ivan wins', $newbery),
        ], 'William H. Armstrong, Louis Sachar and Katherine Applegate were the winning authors.'),
        $round('A summer in the stadium', [
            $event(2000, 'Sydney hosts the Olympics', $summerGames),
            $event(1956, 'Melbourne stages the Summer Games', $summerGames),
            $event(1976, 'Montreal hosts the Summer Games', $summerGames),
        ], 'The first and last cities in this trio are both Australian.'),
        $round('Three White House arrivals', [
            $event(1981, 'Ronald Reagan takes office', $whiteHouse),
            $event(1945, 'Harry Truman becomes president', $whiteHouse),
            $event(1913, 'Woodrow Wilson takes office', $whiteHouse),
        ], 'Truman entered office 32 years after Wilson and 36 years before Reagan.'),

        $round('Landmarks in Washington', [
            $event(1943, 'The Jefferson Memorial is dedicated', $parks),
            $event(1982, 'The Vietnam Veterans Memorial is dedicated', 'https://www.nps.gov/vive/learn/historyculture/vvmoverview.htm'),
            $event(1885, 'The Washington Monument is dedicated', $parks),
        ], 'Maya Lin was a 21-year-old architecture student when her design for the Vietnam Veterans Memorial won.'),
        $round('Red carpet classics', [
            $event(2004, 'The Return of the King wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/2004'),
            $event(1986, 'Out of Africa wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/1986'),
            $event(1954, 'From Here to Eternity wins Best Picture', 'https://www.oscars.org/oscars/ceremonies/1954'),
        ], 'The Return of the King won every Oscar it was nominated for, all 11 of them.'),
        $round('The final out', [
            $event(2005, 'The White Sox defeat Houston', $baseball),
            $event(1987, 'Minnesota beats St. Louis in the World Series', $baseball),
            $event(2019, 'Washington beats Houston', $baseball),
        ], 'The White Sox swept their series. The other two champions needed seven games.'),
    ],
];
